# bitacora-lectura — servicio HTTP de solo lectura

Servicio de la **Bitácora 1.1.0** que expone el almacén de incidentes mediante una API HTTP
JSON de solo lectura. Implementa el contrato `CONTRATO-API.md` y la decisión `ADR-002`:
un único archivo (`servicio.py`), Python 3.12 o superior y solo biblioteca estándar.

El almacén lo escribe el plugin PHP (temporal + `rename`). Este servicio **no toma `flock`**,
no crea ni modifica archivos y no regenera `indice.json`; se apoya en la lectura atómica del
almacén montado en solo lectura.

## Ejecución

```sh
BITACORA_DIR=/data/bitacora \
LIBRENMS_URL=http://librenms:8000 \
PUERTO=8022 \
python3 -B servicio.py
```

Variables de entorno (ninguna es secreta):

| Variable | Por defecto | Uso |
|---|---|---|
| `BITACORA_DIR` | `/data/bitacora` | Raíz del almacén (`indice.json` e `incidentes/`) |
| `LIBRENMS_URL` | `http://librenms:8000` | URL base de LibreNMS para autorizar tokens |
| `ESCUCHA` | todas las interfaces | Dirección de escucha del servicio |
| `PUERTO` | `8022` | Puerto de escucha |

La exposición del puerto debe hacerse solo en una interfaz interna (por ejemplo la de la VPN),
nunca publicándolo en todas las interfaces del anfitrión (ver `ADR-002`). El archivo del
servicio puede montarse en solo lectura dentro de un contenedor con la imagen de Python.

## Endpoints

Todas las respuestas son JSON UTF-8 (`Content-Type: application/json; charset=utf-8`) con
`Cache-Control: no-store`. Los errores tienen la forma `{"error": "mensaje en español"}`.

| Método y ruta | Autorización | Respuesta |
|---|---|---|
| `GET /salud` | No | `200 {"ok": true}` si `indice.json` se puede leer y es un objeto JSON; si no, `503 {"ok": false}`. No devuelve nada más. |
| `GET /incidentes` | Sí | Listado paginado: `{"total", "pagina", "por_pagina", "incidentes", "avisos"}`. |
| `GET /incidentes/{codigo}` | Sí | `200 {"incidente": <archivo>, "resumen": <elemento del índice o null>}`. El código debe cumplir `^INC-\d{4}-\d{3,5}$`. |
| `GET /equipos/{id}/incidentes` | Sí | Igual que `/incidentes` con `equipo={id}`; el `id` es un entero positivo. No admite `equipo` en la query. |

Filtros de `/incidentes` (y de `/equipos/{id}/incidentes`, salvo `equipo`):

- `estado`: `abierto` o `cerrado`.
- `equipo`: id entero positivo; coincide si el incidente incluye ese equipo.
- `desde`, `hasta`: fechas `AAAA-MM-DD` válidas, comparadas con los 10 primeros caracteres
  de `abierto`, inclusive en ambos extremos; `desde > hasta` es inválido.
- `q`: de 1 a 200 caracteres; búsqueda sin distinguir mayúsculas en código, título, nombres
  de equipos del índice o texto de las entradas del archivo del incidente. Vacío equivale a
  no filtrar.
- `pagina` (por defecto 1) y `por_pagina` (por defecto 50, entre 1 y 200).
- Un parámetro desconocido o repetido, o con valor inválido, responde `400`. La página fuera
  de rango devuelve una lista vacía con el `total` filtrado.
- Orden: `abierto` descendente (texto `AAAA-MM-DD hh:mm:ss`) y, a igualdad, `codigo`
  descendente; los elementos sin `abierto` de tipo texto van al final (entre ellos, `codigo`
  descendente).

## Autorización y caché

Salvo `/salud`, se exige la cabecera `X-Auth-Token` con un token de LibreNMS con formato
`{id}|{secreto}` (`^[0-9]+\|[A-Za-z0-9]{20,}$`). Si falta o no cumple el formato responde
`401` sin consultar la red.

Si el formato es válido se consulta `GET {LIBRENMS_URL}/api/v0/pollers` con la misma
cabecera, timeout de 3 segundos y sin seguir redirecciones:

- `200` → continúa con la petición.
- `401` → `401`; `403` → `403`.
- cualquier otra respuesta (redirecciones, 404, 5xx), error de red o demora → `503`.

La caché en memoria usa como clave el SHA-256 del token: `200` durante 60 s, `401`/`403`
durante 10 s; los `503` no se guardan. Admite como máximo 1000 entradas; al llenarse descarta
primero las vencidas y después las más antiguas.

## Almacén dañado o ausente

- Si `indice.json` falta, no se puede leer, no es JSON válido o no es un objeto, el listado y
  las fichas responden `503` con `{"error": "El almacén no está disponible"}` y `/salud`
  responde `503 {"ok": false}`.
- En el listado, un archivo de incidente faltante, ilegible o con JSON inválido se omite y se
  agrega el aviso `"INC-…: no se pudo leer el archivo; se omite"`. El `total` no lo cuenta.
- En una ficha, un archivo faltante da `404`; uno ilegible, con JSON inválido o con `codigo`
  distinto del pedido da `500`.
- Los archivos de incidente leídos se cachean en memoria por ruta, con la firma
  `(st_ino, st_mtime_ns, st_ctime_ns, st_size)` y un tamaño acotado: un reemplazo por `rename` (otro inodo) o
  un cambio de permisos (otro ctime) invalidan la caché aunque el mtime y el tamaño se repitan.

## Auditoría

Cada petición (incluidas `/salud` y las respuestas de error) escribe una línea en `stdout`
con `flush`, por ejemplo:

```
2026-12-22T15:04:05Z token=12 GET /incidentes 200
```

La fecha es UTC; `token` es solo la parte numérica anterior a `|` (o `-` si no corresponde),
la ruta va sin query y saneada. Nunca se registra el token completo, su secreto ni su hash.
No se usa el log por defecto de `http.server`.

## Salvedad de autorización del ADR-002

La autorización depende de que `GET /api/v0/pollers` exija el permiso de pollers de
LibreNMS. En la versión verificada pasan `admin` y `global-read`, mientras que el rol `user`
recibe `403`. Como consecuencia, un rol personalizado que tenga `poller.view`, `poller.update`
o `poller.delete` **también puede leer la bitácora** a través de esta API. Conviene revisar la
policy de pollers en cada actualización de LibreNMS; además, por la caché, revocar un token o
quitar un rol puede tardar hasta 60 s en reflejarse.

## Límites conocidos

- **Sin tope de conexiones ni de intentos.** Cada token bien formado y distinto genera una consulta a LibreNMS; la caché solo
  ayuda con tokens repetidos. Lo acota publicar el puerto solo en una red interna. Si alguna vez se expone más, poner delante
  un proxy con límite de tasa.
- **`/salud` responde sin token, a propósito.** Solo dice `{"ok": true|false}`, sin datos, para el healthcheck del contenedor.
- Cada conexión se corta tras 10 s sin actividad, para que las conexiones lentas no retengan hilos.

## Contenedor (ejemplo de Docker Compose)

```yaml
  bitacora-lectura:
    image: python:3.13.18-alpine3.25      # tag fijo
    command: ["python3", "-B", "/app/servicio.py"]
    user: "1000:1000"                      # el dueño del almacén
    read_only: true
    cap_drop: [ALL]
    security_opt: ["no-new-privileges:true"]
    environment: {BITACORA_DIR: /data/bitacora, LIBRENMS_URL: "http://librenms:8000"}
    volumes:
      - ./plugins/Bitacora/lectura:/app:ro
      - ./datos-librenms/bitacora:/data/bitacora:ro   # solo la carpeta del almacén, nunca todo /data
    ports: ["192.0.2.10:8022:8022"]                   # IP interna; nunca 0.0.0.0
    mem_limit: 64m
    pids_limit: 64
```
Montar solo `bitacora/` y no todo el `/data` de LibreNMS: ahí también están su configuración y sus claves.
El servicio no recibe ninguna variable secreta ni key propia.

## Pruebas

Desde este directorio:

```sh
python3 -B -m unittest discover -s pruebas -v
```

Para ejecutar la misma batería sin red, en un contenedor con el directorio montado en solo
lectura:

```sh
docker run --rm --network none -u 1000:1000 -v "$PWD:/l:ro" -w /l \
  python:3.13.18-alpine3.25 python3 -B -m unittest discover -s pruebas
```

Las pruebas levantan el servicio en un hilo local y un LibreNMS falso en otro, usan un
almacén sintético en un directorio temporal y comprueban autorización, caché, rutas,
filtros, daños del almacén, cabeceras, auditoría y que el almacén no se modifica.
