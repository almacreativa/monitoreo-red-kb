# ADR-002 — API de solo lectura del almacén en un servicio aparte, autorizado por `GET /api/v0/pollers`

**Estado:** aceptado (versión 1.1.0)

## Contexto
El cliente `bitacora listar|ver` lee el eventlog de LibreNMS, que se purga (30 días por defecto): desde otra máquina no se
ve el historial completo, que sí está en el almacén (`/data/bitacora`, ADR-001). Un plugin local no puede registrar rutas
de API (el provider es diferido y no carga en consola), así que hace falta un servicio aparte.

La API de LibreNMS no informa a qué usuario pertenece un token ni sus roles. `GET /api/v0/ping` responde 200 a cualquier
token válido, incluido el del rol `user`, que en la interfaz no puede ver la página del plugin (exige `global-read`).

## Opciones de autorización
| Opción | Resultado |
|---|---|
| `ping` solo | Descartada: deja leer a cualquier usuario con token, también al rol `user`. |
| `ping` + lista de ids de token permitidos | Descartada: otra lista que mantener a mano, separada de los roles de LibreNMS. |
| `ping` + consulta a la base (`personal_access_tokens` → roles) | Descartada: duplica lógica de Sanctum y exige credenciales de la base. |
| **`GET /api/v0/pollers`** | **Elegida:** la ruta exige `can:viewAny,App\Models\Poller`. Pasan `admin` (`Gate::before`) y `global-read` (`Gate::before` para habilidades `view*`); `user` recibe 403. Coincide con quién ve la página. Sin claves propias. |

Verificado en LibreNMS 26.9.1.1 con un token por rol: admin 200, global-read 200, user 403, usuario deshabilitado 401,
token inexistente 401 (`ping` dio 200 a los tres roles).

## Decisión
1. **Autorización:** cada consulta reenvía el token (`X-Auth-Token`) a `GET /api/v0/pollers`. 200 → sigue; 401 → 401; 403 → 403;
   cualquier otra respuesta, error de red o demora de más de 3 s → **503**. Falla cerrado.
2. **Formato del token** validado antes de usar la red (`^\d+\|[A-Za-z0-9]{20,}$`); si no cumple, 401 sin consultar a LibreNMS.
3. **Caché** en memoria, acotada, con clave SHA-256 del token: 200 durante 60 s, 401/403 durante 10 s, 503 nunca.
   Consecuencia: revocar un token o quitar un rol tarda hasta 60 s en verse.
4. **Auditoría:** una línea por consulta en la salida estándar: fecha UTC, número de token (la parte `{id}`), método, ruta y estado.
   La API no informa el usuario; el número de token se cruza con `personal_access_tokens` si hace falta. Nunca el token ni su hash.
5. **Solo lectura:** el almacén se monta `:ro`; el servicio no toma `flock` y se apoya en el `rename` atómico del plugin.
   Si falta o no se puede leer `indice.json` → 503 (no regenera nada). Un `INC-*.json` dañado → 500 en su ficha; en el listado se omite y se avisa.
6. **Implementación:** Python 3, solo biblioteca estándar, un archivo (`lectura/servicio.py`), en un contenedor con la imagen oficial
   `python` (tag fijo), el script montado en solo lectura, sistema de archivos de solo lectura, sin capacidades, sin variables secretas.
7. **Exposición:** el puerto se publica solo en una IP interna (por ejemplo la de la VPN), nunca en `0.0.0.0`: Docker publica por
   delante del firewall del host.

## Consecuencias
- Un rol personalizado con `poller.view`, `poller.update` o `poller.delete` también puede leer la bitácora por esta API.
- La autorización depende de la policy de pollers de LibreNMS: revisarla en cada actualización de LibreNMS
  (`routes/api.php`, `app/Policies/PollerPolicy.php`, `Gate::before` en `AppServiceProvider`).
- **Límite conocido: sin tope de conexiones ni de intentos.** Cada token bien formado y distinto genera una consulta a LibreNMS (la caché solo ayuda con tokens
  repetidos). Lo acota que el servicio escuche solo en una red interna; si alguna vez se expone más, poner delante un proxy con límite de tasa.
- **`/salud` responde sin token, a propósito:** solo dice `{"ok": true|false}` (si el índice se puede leer), sin datos, para el healthcheck del contenedor.
- El listado sale ordenado por `abierto` descendente y después `codigo` descendente (el mismo criterio del plugin), sin depender del orden de `indice.json`:
  la paginación lo necesita.
- Si LibreNMS agrega un endpoint tipo `/api/v0/me` o permisos por ruta para `global-read`, conviene cambiar a ese mecanismo.
- El cliente usa el servicio si se configura `BITACORA_API_URL`; si no, sigue leyendo el eventlog como antes.
