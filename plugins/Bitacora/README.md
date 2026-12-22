# Plugin local "Bitácora" para LibreNMS — 1.1.0

Bitácora de incidencias **dentro de LibreNMS**, sin tablas propias ni plataforma externa.

- **Modelo:** un incidente `INC-AAAA-NNN` es una lista de entradas (apertura, notas, cierre con causa) sobre uno o más equipos.
- **Dónde se guarda:** un JSON por incidente en `/data/bitacora/incidentes/`. Es **permanente**: no depende del eventlog, que LibreNMS
  purga (30 días por defecto). Motivos y alternativas: [`docs/ADR-001-almacen-propio.md`](docs/ADR-001-almacen-propio.md).
- **Eventlog:** cada entrada se copia al eventlog de sus equipos (`type = incidencia`, `reference` = código, `message` = `[APERTURA|NOTA|CIERRE · causa: …] texto`)
  y las filas de ese tipo que lleguen por otra vía (por ejemplo la API) se incorporan solas.
- **Vistas:** *Overview → Bitácora* (abiertos, cerrados, línea de tiempo, duración, alertas) y un panel en la ficha de cada equipo.
- **Alertas:** se muestran las del `alert_log` de los equipos del incidente, desde 30 min antes de la apertura hasta 10 min después del
  cierre. Al cerrar quedan **congeladas** en el incidente, porque `alert_log` también se purga. Si un equipo tuvo otro problema en esa ventana, también aparece.
- **Equipos dados de baja:** el incidente conserva el nombre que tenían.

## Instalación (Docker)
```yaml
  librenms:
    volumes:
      - ./data:/data                                                        # el volumen habitual de LibreNMS
      - ./plugins/Bitacora:/opt/librenms/app/Plugins/Bitacora:ro
      - ./plugins/Bitacora/ruta:/opt/librenms/html/plugins/Bitacora:ro      # registro (nuevo en 0.2.0)
```
`docker compose up -d librenms`. El plugin se registra y activa solo. En una instalación nativa: copiar la carpeta a `app/Plugins/Bitacora`, enlazar
`html/plugins/Bitacora` a su subcarpeta `ruta/` y definir `BITACORA_DIR` para PHP-FPM y la consola con una carpeta escribible y respaldada.

**Al actualizar desde 0.1.x:** agregar el segundo mount y recrear el contenedor. La primera visita incorpora lo que quede en el eventlog. Lo ya purgado se
puede recuperar de un respaldo de la base con `cli/importar.php`. Después de cambiar el PHP conviene reiniciar el contenedor: opcache tarda hasta 60 s.

## Quién puede qué
Leer: `global-read`. Registrar: `plugin.admin`, o los operadores elegidos (ver abajo). Las filas que llegan por el eventlog se aceptan solo si su usuario puede registrar; las que no tienen un usuario
de LibreNMS son escrituras internas del servidor y se aceptan.

## Desde otra máquina
`cliente/bitacora` es un solo archivo (Python ≥3.9, sin dependencias) que usa la API nativa de LibreNMS. Copiarlo al `PATH` y configurar `~/.config/bitacora/config` con permisos 600:
```
BITACORA_URL=http://librenms.ejemplo.test:8000
BITACORA_TOKEN=…        # un token propio por máquina o persona (LibreNMS → API)
```
```bash
bitacora abrir -e router-norte -e olt-centro "Corte de fibra entre norte y centro"   # imprime INC-AAAA-NNN
bitacora nota INC-2026-012 "Cuadrilla en camino"
bitacora cerrar INC-2026-012 --causa fibra "Empalme reparado"
bitacora listar; bitacora ver INC-2026-012
```
- El código lo asigna el servidor al incorporar la entrada: `abrir` espera hasta 3 minutos. Si se corta la red a mitad de un envío, se reintenta con `--clave` sin duplicar.
- El usuario del token necesita poder registrar. Si no puede, LibreNMS acepta el envío pero la Bitácora lo rechaza: queda a la vista en la página y `ver` no lo muestra.
- `listar` y `ver` leen el eventlog: alcanzan lo que LibreNMS todavía no purgó (30 días de fábrica). Los incidentes **abiertos** aparecen siempre: si la purga se lleva
  la apertura, la sincronización la vuelve a escribir con su fecha original (las notas viejas, no). El historial completo está en la página.
- **Historial completo desde otra máquina (1.1.0):** si está instalado el servicio de lectura (ver abajo), agregar `BITACORA_API_URL=http://librenms.ejemplo.test:8022`
  al archivo (o al entorno). `listar` y `ver` leen entonces el almacén completo con el mismo token. Si el servicio rechaza el token (401/403) es un error y no
  se usa el eventlog; si el servicio no responde, se avisa por stderr y se usa el eventlog como antes. `abrir`, `nota` y `cerrar` no cambian.

**Tokens.** Cada máquina usa el suyo: así se revoca uno sin cortar al resto. Las entradas quedan a nombre del usuario dueño del token.
- Crear: con la sesión de ese usuario, menú del engranaje → *API* → *API Tokens* (requiere el permiso `api.access`); o en el servidor, `lnms api:token-create USUARIO --name=bitacora-taller`.
  Se muestra una sola vez.
- Revocar: borrarlo en esa pantalla, o `lnms api:token-list USUARIO` y `lnms api:token-revoke USUARIO ID`. El cliente pasa a responder `HTTP 401`.
- El token abre toda la API con los permisos de ese usuario, no solo la Bitácora: guardarlo únicamente en el archivo 600, nunca en scripts ni en el historial de la consola.

**Sin el cliente:** `POST /api/v0/devices/{equipo}/eventlog` con `{"type":"incidencia","reference":"NUEVO","text":"[APERTURA #clave-unica] texto"}`. Con la misma clave en varios
equipos es un solo incidente; después, `reference` pasa a tener el código. Notas y cierres: `[NOTA] …`, `[CIERRE · causa: fibra] …` con `reference` = código.

**Servicio de lectura (opcional, 1.1.0):** `lectura/servicio.py` expone el almacén por HTTP, solo lectura, con el token de la API de LibreNMS. Autoriza consultando
`GET /api/v0/pollers` con ese token: pasan `admin` y `global-read`; `user` recibe 403. Va en un contenedor aparte con el almacén montado en solo lectura y el
puerto publicado solo en una IP interna. Detalles y despliegue: [`lectura/README.md`](lectura/README.md); motivos: [`docs/ADR-002-api-lectura.md`](docs/ADR-002-api-lectura.md).

**Sincronización periódica:** la página incorpora lo nuevo al abrirse. Para no depender de eso, correr `cli/sincronizar.php` cada 1–5 minutos (cron, systemd, Dagu…).

## Operadores
En *Plugins → Bitacora → Settings* un administrador marca quiénes más pueden abrir, anotar y cerrar. Solo valen usuarios con lectura global (`global-read`); si la pierden, dejan de
poder. No cambia roles ni otros permisos. Sin nadie marcado, registra únicamente `plugin.admin`.

## Alertas por código
Escribir el código (`INC-2026-012`) en la nota del Ack suma esa alerta al incidente, aunque sea de otro equipo. No cambia su estado ni su duración. Vale para cualquiera que pueda
hacer Ack en LibreNMS. Quitar un Ack (UnAck) no asocia nada. Si el código no existe y el Ack fue por la web, la página lo avisa; por API, no.
Un Ack por API se pierde si la alerta se recupera antes de la sincronización siguiente, porque LibreNMS vacía la nota.

## Reportes
Botón **Reportes** de la página: duración media (MTTR), mediana y máxima, por causa, por mes y por equipo, con filtro de fechas y descarga en CSV. Definiciones exactas en
[docs/REPORTES.md](docs/REPORTES.md).

## Consola
```bash
P=app/Plugins/Bitacora/cli   # docker exec -u librenms <contenedor> php …
php $P/sincronizar.php                        # incorpora lo nuevo del eventlog y congela alertas (una línea JSON)
php $P/importar.php archivo.json --simular    # {"entradas":[filas del eventlog], "equipos":{"12":"nombre"}}
php $P/borrar.php INC-2026-010 --confirmar    # solo para pruebas: el código no se vuelve a usar
```

## Archivos
`incidentes/*.json` es la fuente de verdad. `indice.json` y `resumen.json` se pueden borrar: se regeneran. `estado.json` guarda el contador de códigos, que nunca
retrocede. Un archivo dañado no rompe la página: se avisa, no se sobrescribe, y se restaura desde el respaldo.

## Desarrollo
Pruebas sin LibreNMS ni base: `php pruebas/correr.php [filtro]`, `python3 -m unittest discover -s cliente/pruebas` y `python3 -B -m unittest discover -s lectura/pruebas`.
- `lectura/` no puede tener archivos `.php`: esa carpeta queda dentro del plugin montado en LibreNMS.
- En la raíz del plugin **toda clase debe ser un hook**: cualquier otra rompe toda la interfaz. Lo demás va en subcarpetas.
- Una excepción en un hook **desactiva el plugin** (`lnms plugin:enable Bitacora` lo reactiva). Un error en `menu.blade.php` rompe todas las páginas.
- La página de un plugin v2 solo acepta GET. Para registrar se usa la ruta estándar de plugins v1 (`POST plugin/v1/Bitacora`), que incluye `ruta/Bitacora.inc.php` con sesión y CSRF.
- LibreNMS pone `<base href="/">`: usar siempre `url()`.

## Versiones
- **1.1.0 (2026-12):** servicio de lectura `lectura/servicio.py` (historial completo por HTTP, solo lectura, autorizado por `GET /api/v0/pollers`); el cliente
  lo usa para `listar` y `ver` si se configura `BITACORA_API_URL`. El código PHP del plugin no cambia (las vistas siguen diciendo 1.0.0).
- **1.0.0 (2026-12):** primera versión estable. La recuperación de una alerta asociada por código se suma aunque LibreNMS ya haya vaciado la nota; un UnAck no asocia.
- **0.5.0 (2026-12):** operadores que no son administradores; alertas asociadas por el código en la nota del Ack.
- **0.4.0 (2026-12):** pantalla de reportes con filtro de fechas y descarga en CSV; los incidentes abiertos siguen visibles para el cliente aunque el eventlog se purgue.
- **0.3.0 (2026-12):** cliente remoto `bitacora`, aperturas por API con código asignado por el servidor, sincronización periódica. Reutilizar una clave con otro texto ya no pierde
  la entrada; el texto largo que llega por el eventlog se conserva entero; las alertas se muestran resumidas (totales y últimas 10) y completas en la ficha; duración en español.
- **0.2.0 (2026-12):** almacén propio y permanente; códigos que nunca se repiten; registro a nombre de quien lo envía, sin pisarse ni duplicarse; una fecha futura da
  error y una vieja se acepta; el texto con `<` ya no se recorta; alertas y nombres de equipos congelados; paginación; menú liviano.
- **0.1.1 (2026-10-18):** el formulario no pierde lo escrito si hay un error; validación previa; sugerencias de código.
- **0.1 (beta, 2026-10-16):** primera versión, sobre el eventlog.
