#!/usr/bin/env python3
"""Servicio HTTP de solo lectura para el almacén de la Bitácora (Bitácora 1.1.0)."""

from __future__ import annotations

import hashlib
import json
import os
import re
import sys
import threading
import time
import urllib.error
import urllib.request
from collections import OrderedDict
from datetime import date, datetime, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qsl

CONTENT_TYPE_JSON = "application/json; charset=utf-8"

TOKEN_RE = re.compile(r"[0-9]+\|[A-Za-z0-9]{20,}")
TOKEN_ID_RE = re.compile(r"[0-9]{1,20}")
CODIGO_RE = re.compile(r"INC-[0-9]{4}-[0-9]{3,5}")
ID_EQUIPO_RE = re.compile(r"[1-9][0-9]{0,9}")
FECHA_RE = re.compile(r"[0-9]{4}-[0-9]{2}-[0-9]{2}")
ENTERO_RE = re.compile(r"[0-9]+")
RUTA_PERMITIDA_RE = re.compile(r"[A-Za-z0-9/_-]+")
RUTA_AUDITORIA_INVALIDA_RE = re.compile(r"[^A-Za-z0-9/_.%-]")
METODO_AUDITORIA_RE = re.compile(r"[A-Z]{1,10}")

PARAMETROS_LISTADO = frozenset(
    {"estado", "equipo", "desde", "hasta", "q", "pagina", "por_pagina"}
)
PARAMETROS_EQUIPOS = PARAMETROS_LISTADO - {"equipo"}


class ErrorParametro(ValueError):
    pass


def token_valido(token: str | None) -> bool:
    return bool(token) and TOKEN_RE.fullmatch(token) is not None


def numero_token(token: str | None) -> str:
    if not token:
        return "-"
    parte = token.split("|", 1)[0]
    if TOKEN_ID_RE.fullmatch(parte):
        return parte
    return "-"


def ruta_cruda_valida(ruta: str) -> bool:
    if not ruta or not ruta.startswith("/"):
        return False
    if "%" in ruta or ".." in ruta or "//" in ruta:
        return False
    return RUTA_PERMITIDA_RE.fullmatch(ruta) is not None


def codigo_valido(codigo: str) -> bool:
    return CODIGO_RE.fullmatch(codigo) is not None


def validar_id_equipo(valor: str) -> int:
    if ID_EQUIPO_RE.fullmatch(valor) is None:
        raise ErrorParametro("Identificador de equipo inválido")
    return int(valor)


def fecha_valida(valor: str) -> bool:
    if FECHA_RE.fullmatch(valor) is None:
        return False
    try:
        date.fromisoformat(valor)
    except ValueError:
        return False
    return True


def parsear_query(query: str) -> dict[str, str]:
    if not query:
        return {}
    parametros: dict[str, str] = {}
    for clave, valor in parse_qsl(query, keep_blank_values=True):
        if clave in parametros:
            raise ErrorParametro(f"Parámetro repetido: {clave}")
        parametros[clave] = valor
    return parametros


def validar_parametros(
    parametros: dict[str, str], permitidos: frozenset[str]
) -> dict[str, str]:
    for clave in parametros:
        if clave not in permitidos:
            raise ErrorParametro(f"Parámetro desconocido: {clave}")
    return parametros


class Filtros:
    def __init__(
        self,
        estado: str | None = None,
        equipo: int | None = None,
        desde: str | None = None,
        hasta: str | None = None,
        q: str | None = None,
        pagina: int = 1,
        por_pagina: int = 50,
    ) -> None:
        self.estado = estado
        self.equipo = equipo
        self.desde = desde
        self.hasta = hasta
        self.q = q
        self.pagina = pagina
        self.por_pagina = por_pagina


def validar_filtros(parametros: dict[str, str], permitidos: frozenset[str]) -> Filtros:
    validar_parametros(parametros, permitidos)
    filtros = Filtros()

    if "estado" in parametros:
        estado = parametros["estado"]
        if estado not in ("abierto", "cerrado"):
            raise ErrorParametro("El estado debe ser abierto o cerrado")
        filtros.estado = estado

    if "equipo" in parametros:
        filtros.equipo = validar_id_equipo(parametros["equipo"])

    if "desde" in parametros:
        desde = parametros["desde"]
        if not fecha_valida(desde):
            raise ErrorParametro("La fecha desde no es válida")
        filtros.desde = desde

    if "hasta" in parametros:
        hasta = parametros["hasta"]
        if not fecha_valida(hasta):
            raise ErrorParametro("La fecha hasta no es válida")
        filtros.hasta = hasta

    if filtros.desde is not None and filtros.hasta is not None:
        if filtros.desde > filtros.hasta:
            raise ErrorParametro("La fecha desde es posterior a la fecha hasta")

    if "q" in parametros:
        q = parametros["q"]
        if len(q) > 200:
            raise ErrorParametro("El texto de búsqueda es demasiado largo")
        filtros.q = q or None

    if "pagina" in parametros:
        valor = parametros["pagina"]
        if ENTERO_RE.fullmatch(valor) is None:
            raise ErrorParametro("El número de página no es válido")
        try:
            pagina = int(valor)
        except ValueError as exc:
            raise ErrorParametro("El número de página no es válido") from exc
        if pagina < 1:
            raise ErrorParametro("El número de página no es válido")
        filtros.pagina = pagina

    if "por_pagina" in parametros:
        valor = parametros["por_pagina"]
        if ENTERO_RE.fullmatch(valor) is None:
            raise ErrorParametro("El tamaño de página no es válido")
        try:
            por_pagina = int(valor)
        except ValueError as exc:
            raise ErrorParametro("El tamaño de página no es válido") from exc
        if not 1 <= por_pagina <= 200:
            raise ErrorParametro("El tamaño de página debe estar entre 1 y 200")
        filtros.por_pagina = por_pagina

    return filtros


def reconocer_ruta(ruta: str) -> tuple[str, str | None]:
    if ruta == "/salud":
        return ("salud", None)
    if ruta == "/incidentes":
        return ("listado", None)
    prefijo = "/incidentes/"
    if ruta.startswith(prefijo):
        resto = ruta[len(prefijo) :]
        if resto and "/" not in resto:
            return ("ficha", resto)
        return ("desconocida", None)
    prefijo_equipos = "/equipos/"
    if ruta.startswith(prefijo_equipos):
        resto = ruta[len(prefijo_equipos) :]
        partes = resto.split("/")
        if len(partes) == 2 and partes[1] == "incidentes" and partes[0]:
            return ("equipos", partes[0])
        return ("desconocida", None)
    return ("desconocida", None)


def sanitizar_ruta_auditoria(ruta: str) -> str:
    return RUTA_AUDITORIA_INVALIDA_RE.sub("?", ruta)[:200]


def sanitizar_metodo(metodo: str | None) -> str:
    """El método lo elige el cliente: fuera de [A-Z]{1,10} se registra como '?'."""
    if metodo and METODO_AUDITORIA_RE.fullmatch(metodo):
        return metodo
    return "?"


def formatear_auditoria(
    token: str | None,
    metodo: str,
    ruta: str,
    estado: int,
    ahora: datetime | None = None,
) -> str:
    momento = ahora or datetime.now(timezone.utc)
    fecha = momento.astimezone(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
    return (
        f"{fecha} token={numero_token(token)} {sanitizar_metodo(metodo)} "
        f"{sanitizar_ruta_auditoria(ruta)} {estado}"
    )


class CacheAutorizacion:
    def __init__(
        self,
        maximo: int = 1000,
        reloj=None,
        ttl_ok: float = 60.0,
        ttl_denegado: float = 10.0,
    ) -> None:
        self.maximo = maximo
        self.reloj = reloj or time.monotonic
        self.ttl_ok = ttl_ok
        self.ttl_denegado = ttl_denegado
        self._datos: OrderedDict[str, tuple[int, float]] = OrderedDict()
        self._lock = threading.Lock()

    def obtener(self, clave: str) -> int | None:
        with self._lock:
            entrada = self._datos.get(clave)
            if entrada is None:
                return None
            estado, vence = entrada
            if self.reloj() >= vence:
                del self._datos[clave]
                return None
            return estado

    def guardar(self, clave: str, estado: int) -> None:
        if estado == 200:
            ttl = self.ttl_ok
        elif estado in (401, 403):
            ttl = self.ttl_denegado
        else:
            return
        with self._lock:
            if self.maximo <= 0:
                return
            ahora = self.reloj()
            self._datos.pop(clave, None)
            if len(self._datos) >= self.maximo:
                vencidas = [
                    existente
                    for existente, (_, vence) in self._datos.items()
                    if vence <= ahora
                ]
                for existente in vencidas:
                    del self._datos[existente]
                while len(self._datos) >= self.maximo:
                    self._datos.popitem(last=False)
            self._datos[clave] = (estado, ahora + ttl)

    def tamano(self) -> int:
        with self._lock:
            return len(self._datos)


class SinRedirecciones(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


class Autorizador:
    def __init__(
        self,
        url_base: str,
        timeout: float = 3.0,
        reloj=None,
        cache: CacheAutorizacion | None = None,
    ) -> None:
        self.reloj = reloj or time.monotonic
        self.timeout = timeout
        self.url_pollers = url_base.rstrip("/") + "/api/v0/pollers"
        self.cache = cache if cache is not None else CacheAutorizacion(1000, self.reloj)

    def verificar(self, token: str | None) -> int:
        if not token_valido(token):
            return 401
        clave = hashlib.sha256(token.encode("utf-8")).hexdigest()
        cacheado = self.cache.obtener(clave)
        if cacheado is not None:
            return cacheado
        estado = self._consultar(token)
        if estado in (200, 401, 403):
            self.cache.guardar(clave, estado)
        return estado

    def _consultar(self, token: str) -> int:
        peticion = urllib.request.Request(
            self.url_pollers,
            headers={"X-Auth-Token": token},
            method="GET",
        )
        abridor = urllib.request.build_opener(
            SinRedirecciones(), urllib.request.ProxyHandler({})
        )
        try:
            with abridor.open(peticion, timeout=self.timeout) as respuesta:
                codigo = respuesta.getcode()
        except urllib.error.HTTPError as error:
            codigo = error.code
            try:
                error.close()
            except Exception:
                pass
        except Exception:
            return 503
        if codigo == 200:
            return 200
        if codigo == 401:
            return 401
        if codigo == 403:
            return 403
        return 503


class Config:
    def __init__(
        self,
        bitacora_dir: str = "/data/bitacora",
        librenms_url: str = "http://librenms:8000",
        escucha: str = "0.0.0.0",
        puerto: int = 8022,
    ) -> None:
        self.bitacora_dir = bitacora_dir
        self.librenms_url = librenms_url
        self.escucha = escucha
        self.puerto = puerto

    @classmethod
    def desde_entorno(cls) -> "Config":
        return cls(
            bitacora_dir=os.environ.get("BITACORA_DIR", "/data/bitacora"),
            librenms_url=os.environ.get("LIBRENMS_URL", "http://librenms:8000"),
            escucha=os.environ.get("ESCUCHA", "0.0.0.0"),
            puerto=int(os.environ.get("PUERTO", "8022")),
        )


class AlmacenNoDisponible(Exception):
    pass


class IncidenteNoEncontrado(Exception):
    pass


class IncidenteDanado(Exception):
    pass


def elemento_coincide_indice(
    elemento: dict, filtros: Filtros, equipo_forzado: int | None = None
) -> bool:
    if filtros.estado is not None and elemento.get("estado") != filtros.estado:
        return False
    equipo = filtros.equipo if equipo_forzado is None else equipo_forzado
    if equipo is not None:
        equipos = elemento.get("equipos")
        if not isinstance(equipos, list):
            return False
        if not any(
            isinstance(item, dict) and item.get("id") == equipo for item in equipos
        ):
            return False
    if filtros.desde is not None or filtros.hasta is not None:
        abierto = elemento.get("abierto")
        if not isinstance(abierto, str):
            return False
        fecha = abierto[:10]
        if filtros.desde is not None and fecha < filtros.desde:
            return False
        if filtros.hasta is not None and fecha > filtros.hasta:
            return False
    return True


def clave_orden(elemento: dict) -> tuple[int, str, str]:
    abierto = elemento.get("abierto")
    codigo = elemento.get("codigo")
    tiene_abierto = isinstance(abierto, str)
    return (
        1 if tiene_abierto else 0,
        abierto if tiene_abierto else "",
        codigo if isinstance(codigo, str) else "",
    )


def coincide_texto(elemento: dict, datos: dict, q: str) -> bool:
    aguja = q.casefold()
    for campo in ("codigo", "titulo"):
        valor = elemento.get(campo)
        if isinstance(valor, str) and aguja in valor.casefold():
            return True
    equipos = elemento.get("equipos")
    if isinstance(equipos, list):
        for item in equipos:
            if isinstance(item, dict):
                nombre = item.get("nombre")
                if isinstance(nombre, str) and aguja in nombre.casefold():
                    return True
    entradas = datos.get("entradas")
    if isinstance(entradas, list):
        for entrada in entradas:
            if isinstance(entrada, dict):
                texto = entrada.get("texto")
                if isinstance(texto, str) and aguja in texto.casefold():
                    return True
    return False


class Servicio:
    def __init__(
        self,
        config: Config,
        reloj=None,
        timeout_librenms: float = 3.0,
        max_cache_autorizacion: int = 1000,
        max_cache_incidentes: int = 256,
    ) -> None:
        self.config = config
        self.raiz = Path(config.bitacora_dir)
        self.reloj = reloj or time.monotonic
        self.autorizador = Autorizador(
            config.librenms_url,
            timeout=timeout_librenms,
            reloj=self.reloj,
            cache=CacheAutorizacion(max_cache_autorizacion, self.reloj),
        )
        self._cache_incidentes: OrderedDict[str, tuple[int, int, int, int, object]] = OrderedDict()
        self._cache_incidentes_max = max_cache_incidentes
        self._lock_incidentes = threading.Lock()

    def cargar_indice(self) -> dict | None:
        try:
            with (self.raiz / "indice.json").open("rb") as archivo:
                datos = json.load(archivo)
        except (OSError, ValueError, RecursionError):
            return None
        if not isinstance(datos, dict):
            return None
        return datos

    def indice_valido(self) -> bool:
        return self.cargar_indice() is not None

    def _quitar_cache_incidente(self, clave: str) -> None:
        with self._lock_incidentes:
            self._cache_incidentes.pop(clave, None)

    def leer_incidente(self, codigo: str) -> tuple[str, object | None]:
        if not codigo_valido(codigo):
            return ("ilegible", None)
        ruta = self.raiz / "incidentes" / f"{codigo}.json"
        clave = str(ruta)
        try:
            estado_archivo = ruta.stat()
        except FileNotFoundError:
            self._quitar_cache_incidente(clave)
            return ("no_existe", None)
        except OSError:
            self._quitar_cache_incidente(clave)
            return ("ilegible", None)
        firma = (
            estado_archivo.st_ino,
            estado_archivo.st_mtime_ns,
            estado_archivo.st_ctime_ns,
            estado_archivo.st_size,
        )
        with self._lock_incidentes:
            entrada = self._cache_incidentes.get(clave)
            if entrada is not None and entrada[:4] == firma:
                self._cache_incidentes.move_to_end(clave)
                return ("ok", entrada[4])
        try:
            bruto = ruta.read_bytes()
        except FileNotFoundError:
            self._quitar_cache_incidente(clave)
            return ("no_existe", None)
        except OSError:
            self._quitar_cache_incidente(clave)
            return ("ilegible", None)
        try:
            datos = json.loads(bruto)
        except (ValueError, RecursionError):
            self._quitar_cache_incidente(clave)
            return ("json_invalido", None)
        if self._cache_incidentes_max > 0:
            with self._lock_incidentes:
                self._cache_incidentes.pop(clave, None)
                while len(self._cache_incidentes) >= self._cache_incidentes_max:
                    self._cache_incidentes.popitem(last=False)
                self._cache_incidentes[clave] = (*firma, datos)
        return ("ok", datos)

    def listar(self, filtros: Filtros, equipo_forzado: int | None = None) -> dict:
        indice = self.cargar_indice()
        if indice is None:
            raise AlmacenNoDisponible()
        seleccionados: list[dict] = []
        avisos: list[str] = []
        for clave, elemento in indice.items():
            if not isinstance(elemento, dict):
                avisos.append(f"{clave}: no se pudo leer el archivo; se omite")
                continue
            if not elemento_coincide_indice(elemento, filtros, equipo_forzado):
                continue
            estado_archivo, datos = self.leer_incidente(str(clave))
            if estado_archivo != "ok" or not isinstance(datos, dict):
                avisos.append(f"{clave}: no se pudo leer el archivo; se omite")
                continue
            if filtros.q is not None and not coincide_texto(elemento, datos, filtros.q):
                continue
            seleccionados.append(elemento)
        seleccionados.sort(key=clave_orden, reverse=True)
        total = len(seleccionados)
        inicio = (filtros.pagina - 1) * filtros.por_pagina
        if inicio >= total:
            pagina = []
        else:
            pagina = seleccionados[inicio : inicio + filtros.por_pagina]
        return {
            "total": total,
            "pagina": filtros.pagina,
            "por_pagina": filtros.por_pagina,
            "incidentes": pagina,
            "avisos": avisos,
        }

    def obtener_ficha(self, codigo: str) -> dict:
        indice = self.cargar_indice()
        if indice is None:
            raise AlmacenNoDisponible()
        estado_archivo, datos = self.leer_incidente(codigo)
        if estado_archivo == "no_existe":
            raise IncidenteNoEncontrado()
        if (
            estado_archivo != "ok"
            or not isinstance(datos, dict)
            or datos.get("codigo") != codigo
        ):
            raise IncidenteDanado()
        return {"incidente": datos, "resumen": indice.get(codigo)}


class Manejador(BaseHTTPRequestHandler):
    servicio: Servicio
    # Corta conexiones lentas o inactivas: que no retengan hilos indefinidamente.
    timeout = 10

    def parse_request(self):
        correcto = super().parse_request()
        if correcto:
            palabras = str(self.raw_requestline, "iso-8859-1").rstrip("\r\n").split()
            if len(palabras) >= 2:
                self.path = palabras[1]
        return correcto

    def log_message(self, format: str, *args) -> None:  # noqa: A002
        pass

    def __getattr__(self, nombre: str):
        if nombre.startswith("do_"):
            return self._atender
        raise AttributeError(nombre)

    def _responder(
        self, estado: int, cuerpo: dict, cabeceras: dict[str, str] | None = None
    ) -> None:
        if not getattr(self, "_auditado", False):
            self._auditar(
                getattr(self, "_token_auditoria", None),
                getattr(self, "_ruta_auditoria", ""),
                estado,
            )
            self._auditado = True
        datos = json.dumps(cuerpo, ensure_ascii=False).encode("utf-8")
        try:
            self.send_response(estado)
            self.send_header("Content-Type", CONTENT_TYPE_JSON)
            self.send_header("Cache-Control", "no-store")
            if cabeceras:
                for nombre, valor in cabeceras.items():
                    self.send_header(nombre, valor)
            self.send_header("Content-Length", str(len(datos)))
            self.end_headers()
            if getattr(self, "command", "") != "HEAD":
                self.wfile.write(datos)
        except OSError:
            self.close_connection = True

    def _auditar(self, token: str | None, ruta: str, estado: int) -> None:
        linea = formatear_auditoria(token, self.command, ruta, estado)
        try:
            print(linea, flush=True)
        except OSError:
            pass

    def do_GET(self) -> None:
        self._atender()

    def _atender(self) -> None:
        self._token_auditoria = self.headers.get("X-Auth-Token")
        self._ruta_auditoria = self.path.partition("?")[0]
        self._auditado = False
        estado = 500
        try:
            estado = self._procesar(self._token_auditoria, self._ruta_auditoria)
        except Exception:
            estado = 500
            try:
                self._responder(500, {"error": "Error interno"})
            except Exception:
                pass
        finally:
            if not self._auditado:
                self._auditar(self._token_auditoria, self._ruta_auditoria, estado)
                self._auditado = True

    def _procesar(self, token: str | None, ruta_cruda: str) -> int:
        if self.command != "GET":
            self._responder(
                405,
                {"error": "Método no permitido"},
                {"Allow": "GET"},
            )
            return 405
        if not ruta_cruda_valida(ruta_cruda):
            self._responder(400, {"error": "Ruta inválida"})
            return 400
        tipo, parametro = reconocer_ruta(ruta_cruda)
        if tipo == "salud":
            if self.servicio.indice_valido():
                self._responder(200, {"ok": True})
                return 200
            self._responder(503, {"ok": False})
            return 503
        if not token_valido(token):
            self._responder(401, {"error": "Token ausente o inválido"})
            return 401
        resultado = self.servicio.autorizador.verificar(token)
        if resultado == 401:
            self._responder(401, {"error": "Token no autorizado"})
            return 401
        if resultado == 403:
            self._responder(403, {"error": "Acceso denegado"})
            return 403
        if resultado != 200:
            self._responder(503, {"error": "No se pudo verificar la autorización"})
            return 503
        if tipo == "desconocida":
            self._responder(404, {"error": "Ruta no encontrada"})
            return 404
        query = self.path.partition("?")[2]
        try:
            if tipo == "ficha":
                if not codigo_valido(parametro or ""):
                    raise ErrorParametro("Código de incidente inválido")
                parametros = parsear_query(query)
                validar_parametros(parametros, frozenset())
            elif tipo == "equipos":
                id_equipo = validar_id_equipo(parametro or "")
                parametros = parsear_query(query)
                filtros = validar_filtros(parametros, PARAMETROS_EQUIPOS)
                equipo_forzado = id_equipo
            else:
                parametros = parsear_query(query)
                filtros = validar_filtros(parametros, PARAMETROS_LISTADO)
                equipo_forzado = None
        except ErrorParametro as error:
            self._responder(400, {"error": str(error) or "Parámetros inválidos"})
            return 400
        try:
            if tipo == "ficha":
                datos = self.servicio.obtener_ficha(parametro or "")
            else:
                datos = self.servicio.listar(filtros, equipo_forzado)
        except AlmacenNoDisponible:
            self._responder(503, {"error": "El almacén no está disponible"})
            return 503
        except IncidenteNoEncontrado:
            self._responder(404, {"error": "Incidente no encontrado"})
            return 404
        except IncidenteDanado:
            self._responder(500, {"error": "No se pudo leer el incidente"})
            return 500
        self._responder(200, datos)
        return 200


class ServidorBitacora(ThreadingHTTPServer):
    daemon_threads = True

    def handle_error(self, request, client_address) -> None:
        pass


def crear_servidor(config: Config, **opciones) -> ThreadingHTTPServer:
    servicio = Servicio(config, **opciones)

    class ManejadorConcreto(Manejador):
        pass

    ManejadorConcreto.servicio = servicio
    return ServidorBitacora((config.escucha, config.puerto), ManejadorConcreto)


def main() -> int:
    config = Config.desde_entorno()
    servidor = crear_servidor(config)
    try:
        servidor.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        servidor.server_close()
    return 0


if __name__ == "__main__":
    sys.exit(main())
