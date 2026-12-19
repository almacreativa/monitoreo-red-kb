# 09 · Bitácora de incidencias: agrupar alertas en un incidente

**Pregunta:** ¿se puede llevar en LibreNMS una bitácora ordenada, donde varias alertas (de distintos
equipos) queden asociadas a **un solo registro de incidencia**, con notas, responsable, causa y cierre?

**Respuesta corta:** LibreNMS **no tiene una entidad "incidente"**. Gestiona alertas individuales
(una por regla y equipo). Para agrupar hace falta una de dos cosas: una **convención** sobre lo que
LibreNMS ya trae, o una **herramienta externa** conectada por un transport.

## 1. Lo que trae LibreNMS (verificado en el código de la 26.9.1.1)

| Función | Qué hace | Límite |
|---|---|---|
| **Ack** (ícono en la tabla de alertas) | Reconoce la alerta y frena las re-notificaciones. Pide una **nota** | La nota es de esa alerta (equipo + regla), no de un incidente |
| **Ack until clear** | El ack dura hasta que la alerta se resuelve; si vuelve, notifica de nuevo | — |
| **Notas de la alerta** | Cada ack/unack **agrega** una línea `fecha - Ack (usuario) nota` a `alerts.note`; no se borra la anterior | Ligada al par equipo+regla |
| **Eventlog** | Registra cada ack con usuario y nota (tipo `alert`) | Por API, el ack no siempre deja rastro en el eventlog (reporte de la comunidad) |
| **Alert log** | Historial de aperturas y cierres con el detalle | No agrupa entre equipos |
| **Dependencias** ([02](02-topologia-dependencias.md)) | Si cae el padre, los hijos no alertan | Reduce el ruido; no crea un registro |
| **Mantenimientos programados** | Silencian alertas en una ventana planificada | — |

## 2. Opción 0 — convención, sin instalar nada

Asignar un **código de incidencia** y usarlo en la nota de **cada** ack relacionado:

```
INC-2026-014 · corte de fibra tramo norte · responsable: <técnico> · causa: en revisión
```

- Todas las alertas del mismo evento quedan con el mismo código en su nota y en el eventlog.
- Buscando `INC-2026-014` en el eventlog se reconstruye la línea de tiempo.
- El registro "maestro" (causa raíz, cierre, lecciones) va en una planilla o documento con el mismo código.

Sirve para empezar **hoy** y crear el hábito. Su límite: depende de la disciplina y no da reportes.

> **Con el plugin [`plugins/Bitacora`](../plugins/Bitacora)** esta convención queda automatizada: el código en la nota del Ack suma la alerta al incidente, el historial es
> permanente y hay reportes (MTTR, causas, equipos).

## 3. Herramientas externas (self-hosted, gratis)

| Herramienta | Integración | ¿Agrupa alertas en un incidente? | Comentario |
|---|---|---|---|
| **GLPI** (tickets + Problemas) | **Transport nativo** | Sí, vía ITIL: cada alerta abre un ticket y varios tickets se vinculan a un **Problema** con causa raíz y responsable | Muy usado en la región; además da inventario. El transport busca un ticket abierto con el mismo título (`[LibreNMS: equipo] regla`): si existe agrega un **seguimiento** en vez de duplicar (la recuperación también entra como seguimiento). Si el técnico lo marcó *Resuelto*: una nueva alerta lo **reabre** y una recuperación lo pasa a **Cerrado**. No lo cierra solo si nadie lo resolvió: el cierre es una decisión humana |
| **Alerta** (alerta.io) | Transport nativo | Sí: deduplica y agrupa por recurso/servicio en una consola | Liviano; es consola de NOC más que bitácora formal |
| **Keep** (keephq) | Provider/webhook | Sí: correlación por reglas (o IA) en incidentes | Moderno, más pesado; verificar estado del proyecto antes de adoptarlo |
| **Grafana OnCall** | Transport nativo | Sí, con guardias y escalamiento | Verificar estado de la versión open source antes de adoptarlo |
| **Zammad / osTicket** | Webhook / transport nativo (osTicket) | No correlaciona: un ticket por alerta; se agrupa a mano | Mesa de ayuda |

## 4. A escala de ISP (1.000–1.500 equipos)

A esta escala el problema no es "dónde anotar", sino **tormentas de alertas**: una caída de un nodo de
distribución puede disparar cientos de alertas a la vez. Conectar LibreNMS directo a un sistema de tickets
sin ordenar antes llena la mesa de tickets basura y el equipo deja de confiar en ella.

### 4.1 Ordenar LibreNMS primero (en este orden)

| # | Qué | Por qué | En esta KB |
|---|---|---|---|
| 1 | **Colecta estable:** RRDCached + Dispatcher Service; pollers distribuidos si un ciclo supera 5 min (un poller rinde ~1.000 equipos según latencia) | Si la colecta se atrasa, las alertas llegan tarde o se pierden | — |
| 2 | **Nombres y ubicaciones normalizados** | Todo lo de abajo se apoya en eso | [05](05-nomenclatura.md) |
| 3 | **Grupos dinámicos** por rol y por sitio/POP | Equipos nuevos entran solos a su grupo | [05](05-nomenclatura.md) |
| 4 | **Dependencias padre→hijo** | Una caída de nodo = **una** alerta. Es la base de cualquier correlación | [02](02-topologia-dependencias.md) + `tools/infer-dependencies.py` |
| 5 | **Reglas por grupo** (no globales) | Umbrales distintos para core y acceso | [07](07-alertas-sin-ruido.md) |
| 6 | **Plantillas y transports por grupo**, con datos estructurados (equipo, sitio, regla, severidad) | El sistema de incidentes necesita esos campos para agrupar | — |
| 7 | **Mantenimientos programados** como hábito | No ensuciar métricas ni bitácora con trabajos planificados | — |

### 4.2 Arquitectura en tres capas

```
LibreNMS (colecta + supresión por dependencias)
   │ webhook / transport
   ▼
Correlación (Keep o Alerta): agrupa ráfagas por sitio/servicio/ventana de tiempo → 1 evento
   │
   ▼
ITSM (GLPI o iTop): ticket/Problema con responsable, causa raíz, cierre y métricas (MTTR, SLA)
```

| Capa | Opciones | Nota |
|---|---|---|
| Correlación | **Keep** (reglas o IA, incidentes), **Alerta** (deduplicación, liviano) | Verificar estado y actividad del proyecto antes de adoptar |
| ITSM / bitácora | **GLPI** (transport nativo; Problemas para agrupar; reportes de SLA), **iTop** (fuerte en CMDB e impacto en servicios, más esfuerzo de mantener), Znuny/OTRS | GLPI no correlaciona solo: deduplica por equipo+regla; la agrupación en Problema es humana |
| Guardias y escalamiento | Opsgenie / JSM (pago, SaaS), Grafana OnCall | Solo si hay guardias 24/7 formales |

### 4.3 Fases sugeridas

1. **Diagnóstico** de la instancia actual con [`tools/diagnostico-librenms.py`](../tools/diagnostico-librenms.py) (solo lectura): reglas, grupos, transports, cobertura de
   dependencias, tiempos de polling, top de alertas ruidosas.
2. **Saneamiento** (4.1). Se mide el antes y el después en cantidad de alertas por evento.
3. **Bitácora mínima:** convención de código de incidencia (sección 2) mientras tanto.
4. **Piloto de correlación + ITSM** con un subconjunto (un POP), luego extender.
5. **Métricas:** MTTA, MTTR, SLA, causas más frecuentes.

**Riesgos:**
- Dependencias desactualizadas silencian alertas reales (falsos negativos). Revisar el diff de
  dependencias periódicamente; no reescribir a ciegas.
- La causa raíz no se automatiza: requiere campos obligatorios al cerrar y disciplina.

## 5. Validación contra la comunidad (2026-10-15)

Un agente de búsqueda revisó foros de operadores (comunidad LibreNMS, r/networking, r/wisp, LACNOG/GTER).
Cruzamos cada afirmación con el código de LibreNMS 26.9.1.1 y con la API de GitHub:

| Afirmación del informe | Verificación | Resultado |
|---|---|---|
| Grafana OnCall OSS fue deprecado | Repo movido a `grafana-cold-storage/oncall`, **archivado** (2026-03-24) | ✅ Confirmado: descartarlo |
| Alerta está estancado | Release v9.1.0 (2026-03), 20 commits en el último año, su autor sigue activo | ❌ Refutado: mantenido, aunque con poco ritmo |
| Keep es el más activo | ≥100 commits en el último año, release v0.54.3 (2026-09); licencia mixta (core abierto + partes enterprise) | ✅ Confirmado; fijar versiones |
| El transport GLPI crea un ticket por alerta, sin deduplicar | El código **busca un ticket abierto** con el mismo título y agrega seguimiento | ❌ Refutado en parte: deduplica por equipo+regla. **Sí es cierto** que no agrupa equipos distintos ni crea Problemas |
| Carrera padre/hijo: el hijo alerta antes de que el padre figure caído | `RunAlerts::isParentDown()` mira `devices.status` del padre **en el momento** de notificar: si el padre aún no se marcó caído, la alerta del hijo sale | ✅ Confirmado |
| Hace falta un adaptador para Alertmanager | LibreNMS trae **transport nativo** `Alertmanager` | ❌ No hace falta adaptador |
| LibreNMS arma dependencias solo, por LLDP | No las arma: solo UI/API/DB. Nuestro script **propone** y un humano aplica | Aclaración: el riesgo existe si se aplica a ciegas |

### Ajustes que adoptamos

1. **Dependencias en dos niveles por sitio** como base para un ISP: el router del POP es el padre de todo
   lo del POP. Sale de la nomenclatura (`SITIO-…`), es estable y fácil de mantener. La inferencia
   (FDB/ARP/LLDP) queda como **auditoría** del árbol, no como fuente única. Cuidado con radioenlaces en
   bridge que dejan pasar LLDP y "saltan" equipos intermedios.
2. **Contra la carrera padre/hijo:** usar el *delay* de las reglas de alerta (p. ej. 2–5 min en reglas de
   equipos de acceso) y fast ping para que el padre se marque caído antes de evaluar a los hijos.
3. **Payload estructurado** en las plantillas: `location`, grupo, rol, padre. Es la clave de agrupación
   de la capa 2.
4. **Capa 2:** Keep (incidentes con UI) o **Alertmanager + Karma** (`group_by: [location]`,
   `inhibit_rules` core→acceso; muy liviano, transport nativo). Alerta queda como opción liviana válida.
5. **Capa 3: humano en el circuito.** Ticket en GLPI/iTop **solo para incidentes correlacionados que
   persisten** más de X minutos; las nuevas alertas del mismo incidente entran como seguimiento; el ticket
   **no se cierra solo** al recuperarse: queda "pendiente de causa raíz". Así MTTA/MTTR no se falsean.
6. **iTop** si se quiere modelar impacto en servicios (torre → OLT → clientes) en una CMDB; GLPI si
   prima la simplicidad y el inventario.

### Fuentes públicas

La validación salió del código de LibreNMS 26.9.1.1 y de repositorios y documentación públicos:

- LibreNMS: [`librenms/librenms`](https://github.com/librenms/librenms) (reglas en `app/LibreNMS/Alert/RunAlerts.php`, transports) y [docs.librenms.org](https://docs.librenms.org) (alerting, transports, mantenimiento programado).
- Grafana OnCall OSS: [`grafana-cold-storage/oncall`](https://github.com/grafana-cold-storage/oncall) — archivado en 2026-03.
- Alerta: [`alerta/alerta`](https://github.com/alerta/alerta).
- Keep: [`keephq/keep`](https://github.com/keephq/keep).
- GLPI: [`glpi-project/glpi`](https://github.com/glpi-project/glpi) y su transport de LibreNMS.
