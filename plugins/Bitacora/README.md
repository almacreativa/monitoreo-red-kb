# Plugin local "Bitácora" para LibreNMS — 0.2.0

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
Leer: `global-read`. Registrar: `plugin.admin`. Las filas que llegan por el eventlog se aceptan solo si su usuario puede registrar; las que no tienen un usuario
de LibreNMS son escrituras internas del servidor y se aceptan.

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
Pruebas sin LibreNMS ni base: `php pruebas/correr.php [filtro]`.
- En la raíz del plugin **toda clase debe ser un hook**: cualquier otra rompe toda la interfaz. Lo demás va en subcarpetas.
- Una excepción en un hook **desactiva el plugin** (`lnms plugin:enable Bitacora` lo reactiva). Un error en `menu.blade.php` rompe todas las páginas.
- La página de un plugin v2 solo acepta GET. Para registrar se usa la ruta estándar de plugins v1 (`POST plugin/v1/Bitacora`), que incluye `ruta/Bitacora.inc.php` con sesión y CSRF.
- LibreNMS pone `<base href="/">`: usar siempre `url()`.

## Versiones
- **0.2.0 (2026-12):** almacén propio y permanente; códigos que nunca se repiten; registro a nombre de quien lo envía, sin pisarse ni duplicarse; una fecha futura da
  error y una vieja se acepta; el texto con `<` ya no se recorta; alertas y nombres de equipos congelados; paginación; menú liviano.
- **0.1.1 (2026-10-18):** el formulario no pierde lo escrito si hay un error; validación previa; sugerencias de código.
- **0.1 (beta, 2026-10-16):** primera versión, sobre el eventlog.
