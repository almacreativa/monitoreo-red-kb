import json
import sys
import threading
import time
from contextlib import contextmanager
from http.client import HTTPConnection
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import urlsplit

import _captura

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import servicio


def crear_token(id_token=12, secreto="Abcdefghij0123456789"):
    token = f"{id_token}|{secreto}"
    _captura.registrar_token(token)
    return token


TOKEN = crear_token()


def escribir_json(ruta: Path, datos) -> None:
    ruta.parent.mkdir(parents=True, exist_ok=True)
    ruta.write_text(json.dumps(datos, ensure_ascii=False), encoding="utf-8")


def crear_almacen(raiz, indice=None, incidentes=None) -> Path:
    raiz = Path(raiz)
    (raiz / "incidentes").mkdir(parents=True, exist_ok=True)
    if indice is not None:
        escribir_json(raiz / "indice.json", indice)
    for codigo, datos in (incidentes or {}).items():
        escribir_json(raiz / "incidentes" / f"{codigo}.json", datos)
    return raiz


def elemento_basico(codigo="INC-2026-001", **cambios):
    elemento = {
        "codigo": codigo,
        "titulo": "Caída del enlace principal",
        "estado": "abierto",
        "abierto": "2026-03-10 08:15:00",
        "cerrado": None,
        "causa": None,
        "segundos": None,
        "intervalos": [["2026-03-10 08:15:00", None]],
        "equipos": [{"id": 7, "nombre": "Borde-Norte.ejemplo.test"}],
        "n_entradas": 1,
        "alertas_congeladas": False,
        "alertas_sin_recuperar": False,
    }
    elemento.update(cambios)
    return elemento


def incidente_basico(codigo="INC-2026-001", texto="Se detecta corte de fibra", **cambios):
    incidente = {
        "esquema": 1,
        "codigo": codigo,
        "rev": 1,
        "entradas": [
            {
                "fecha": "2026-03-10 08:15:00",
                "accion": "apertura",
                "causa": None,
                "texto": texto,
                "usuario": "operador",
                "origen": "manual",
                "clave": "k1",
                "equipos": [{"id": 7, "nombre": "Borde-Norte.ejemplo.test"}],
                "eventos": [],
                "id": 1,
                "registrada": "2026-03-10 08:15:00",
            }
        ],
        "alertas": None,
    }
    incidente.update(cambios)
    return incidente


def crear_almacen_basico(raiz) -> Path:
    codigo = "INC-2026-001"
    return crear_almacen(
        raiz,
        indice={codigo: elemento_basico(codigo)},
        incidentes={codigo: incidente_basico(codigo)},
    )


def instantanea_almacen(raiz) -> list[tuple[str, int, int]]:
    raiz = Path(raiz)
    resultado = []
    for ruta in sorted(raiz.rglob("*")):
        relativa = str(ruta.relative_to(raiz))
        estado = ruta.stat()
        if ruta.is_dir():
            resultado.append((relativa + "/", 0, estado.st_mtime_ns))
        else:
            resultado.append((relativa, estado.st_size, estado.st_mtime_ns))
    return resultado


class RelojFalso:
    def __init__(self, ahora: float = 0.0) -> None:
        self.ahora = ahora

    def __call__(self) -> float:
        return self.ahora

    def avanzar(self, segundos: float) -> None:
        self.ahora += segundos


class _ManejadorLibreNMS(BaseHTTPRequestHandler):
    def log_message(self, format, *args):
        pass

    def do_GET(self):
        falso = self.server.falso
        with falso.lock:
            falso.llamadas += 1
            falso.ultimo_token = self.headers.get("X-Auth-Token")
            codigo = falso.codigo
            demora = falso.demora
            cuerpo = falso.cuerpo
        if demora:
            time.sleep(demora)
        try:
            self.send_response(codigo)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(cuerpo)))
            if 300 <= codigo < 400:
                self.send_header("Location", "/otro")
            self.end_headers()
            if codigo != 204:
                self.wfile.write(cuerpo)
        except OSError:
            pass


class _ServidorLibreNMS(ThreadingHTTPServer):
    daemon_threads = True

    def handle_error(self, request, client_address):
        pass


class LibreNMSFalso:
    def __init__(self):
        self.servidor = _ServidorLibreNMS(("127.0.0.1", 0), _ManejadorLibreNMS)
        self.servidor.falso = self
        self.lock = threading.Lock()
        self.codigo = 200
        self.demora = 0.0
        self.cuerpo = b"{}"
        self.llamadas = 0
        self.ultimo_token = None
        self.hilo = threading.Thread(
            target=lambda: self.servidor.serve_forever(poll_interval=0.05),
            daemon=True,
        )
        self.hilo.start()

    @property
    def url(self) -> str:
        return f"http://127.0.0.1:{self.servidor.server_address[1]}"

    def configurar(self, codigo=None, demora=None, cuerpo=None) -> None:
        with self.lock:
            if codigo is not None:
                self.codigo = codigo
            if demora is not None:
                self.demora = demora
            if cuerpo is not None:
                self.cuerpo = cuerpo

    def llamadas_actuales(self) -> int:
        with self.lock:
            return self.llamadas

    def cerrar(self) -> None:
        self.servidor.shutdown()
        self.servidor.server_close()
        self.hilo.join(timeout=5)


@contextmanager
def librenms_falso():
    falso = LibreNMSFalso()
    try:
        yield falso
    finally:
        falso.cerrar()


@contextmanager
def servicio_http(almacen, url_librenms, **opciones):
    config = servicio.Config(
        bitacora_dir=str(almacen),
        librenms_url=url_librenms,
        escucha="127.0.0.1",
        puerto=0,
    )
    servidor = servicio.crear_servidor(config, **opciones)
    hilo = threading.Thread(
        target=lambda: servidor.serve_forever(poll_interval=0.05), daemon=True
    )
    hilo.start()
    base = f"http://127.0.0.1:{servidor.server_address[1]}"
    try:
        yield base, servidor
    finally:
        servidor.shutdown()
        servidor.server_close()
        hilo.join(timeout=5)


class Respuesta:
    def __init__(self, estado: int, cabeceras, cuerpo: bytes):
        self.estado = estado
        self.cabeceras = {k.lower(): v for k, v in cabeceras}
        self.cuerpo = cuerpo

    def json(self):
        return json.loads(self.cuerpo.decode("utf-8"))

    def cabecera(self, nombre: str):
        return self.cabeceras.get(nombre.lower())


def peticion(
    base: str,
    ruta: str,
    metodo: str = "GET",
    token: str | None = TOKEN,
    cabeceras: dict[str, str] | None = None,
) -> Respuesta:
    partes = urlsplit(base)
    conexion = HTTPConnection(partes.hostname, partes.port, timeout=10)
    envio = dict(cabeceras or {})
    if token is not None:
        envio["X-Auth-Token"] = token
    try:
        conexion.request(metodo, ruta, headers=envio)
        respuesta = conexion.getresponse()
        cuerpo = respuesta.read()
        cabeceras_respuesta = respuesta.getheaders()
        estado = respuesta.status
    finally:
        conexion.close()
    return Respuesta(estado, cabeceras_respuesta, cuerpo)
