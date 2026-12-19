# ADR-001 — Almacén propio en archivos; el eventlog pasa a ser entrada y espejo

**Estado:** aceptado (versión 0.2.0)

## Contexto
Hasta la 0.1.1 los incidentes vivían solo en el `eventlog`. LibreNMS lo purga (`eventlog_purge`, 30 días por
defecto): el historial se perdía y los códigos `INC-AAAA-NNN`, calculados sobre lo que quedaba, podían repetirse.

## Opciones
| Opción | Resultado |
|---|---|
| Tablas propias en la base de LibreNMS | Descartada: `validate.php` las marca como *extra table* y su arreglo automático ejecuta `DROP TABLE`. |
| Otra base o SQLite | Descartada: exige permisos o extensiones que la imagen oficial no trae. |
| `plugins.settings` | Descartada: el POST de *settings* reemplaza el JSON entero. |
| Subir `eventlog_purge` | Descartada: retención global; sigue sin ser un registro permanente. |
| **Un JSON por incidente en `/data/bitacora`** | **Elegida:** persiste con el volumen de datos, entra en el mismo respaldo, se puede leer y reparar a mano. |

## Decisión
1. **Fuente de verdad:** `/data/bitacora/incidentes/INC-AAAA-NNN.json` (`BITACORA_DIR` cambia la raíz). Escritura a un temporal y
   `rename`, siempre bajo un `flock` único. Cada archivo lleva `esquema`.
2. **`indice.json` y `resumen.json` son derivados:** se regeneran si faltan o se rompen. El menú lee solo `resumen.json`.
3. **`estado.json`** guarda el contador por año (nunca baja), el cursor de ingesta, los códigos borrados y los rechazos.
4. **Entrada:** se ingieren las filas nuevas del eventlog con `type = incidencia`. La ingesta es idempotente.
5. **Espejo:** lo registrado en el formulario se guarda primero en el almacén y después se copia al eventlog.
6. **Escritura web:** por la ruta estándar de plugins v1 (`POST plugin/v1/Bitacora`: sesión y CSRF de LibreNMS), no por
   `settings[pending]`. La entrada queda a nombre de quien la envió y no depende de que alguien vuelva a la página.
7. **Equipos y alertas se congelan:** el nombre del equipo se guarda en cada entrada; las alertas, al cerrar el incidente.

## Consecuencias
- Requiere montar también la subcarpeta `ruta/` en `html/plugins/Bitacora` y que PHP pueda escribir en `/data`.
- Sin consultas SQL sobre los incidentes: los filtros trabajan sobre el índice. Adecuado para miles, no para millones.
- Varios servidores web necesitarían compartir `/data/bitacora` con `flock` funcional.
- Quien puede escribir en el eventlog por API con `type = incidencia` puede registrar; la ingesta valida al usuario.
