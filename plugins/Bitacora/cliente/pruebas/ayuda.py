# SPDX-License-Identifier: GPL-3.0-or-later
# Copyright (c) 2026 Alma Creativa
"""Utilidades comunes para las pruebas del cliente bitacora."""

import importlib.machinery
import importlib.util
import json
import os
import subprocess
import sys
import threading
import urllib.parse
import warnings
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

warnings.filterwarnings("ignore", category=ResourceWarning)

RUTA_CLIENTE = Path(__file__).resolve().parents[1] / "bitacora"


def cargar_cliente():
    cargador = importlib.machinery.SourceFileLoader("bitacora_cliente", str(RUTA_CLIENTE))
    especificacion = importlib.util.spec_from_loader("bitacora_cliente", cargador)
    modulo = importlib.util.module_from_spec(especificacion)
    cargador.exec_module(modulo)
    return modulo


def entorno_limpio(extra=None, home=None):
    entorno = {
        k: v for k, v in os.environ.items()
        if not k.startswith("BITACORA_")
    }
    if home is not None:
        entorno["HOME"] = str(home)
    if extra:
        entorno.update(extra)
    return entorno


def ejecutar_cliente(args, entorno=None, texto_entrada=None):
    return subprocess.run(
        [sys.executable, str(RUTA_CLIENTE)] + list(args),
        input=texto_entrada,
        text=True,
        capture_output=True,
        env=entorno if entorno is not None else entorno_limpio(home="/nonexistent"),
        timeout=30,
    )


class ServidorFalso:
    """Servidor HTTP en localhost que registra peticiones y responde lo que diga responder()."""

    def __init__(self):
        self.peticiones = []
        self.lock = threading.Lock()
        self.responder = lambda metodo, ruta, params, cuerpo, cabeceras: (200, {"status": "ok"})
        servidor = self

        class Manejador(BaseHTTPRequestHandler):
            def log_message(self, formato, *argumentos):
                pass

            def _atender(self):
                partes = urllib.parse.urlsplit(self.path)
                largo = int(self.headers.get("Content-Length") or 0)
                bruto = self.rfile.read(largo) if largo else b""
                try:
                    cuerpo = json.loads(bruto.decode("utf-8")) if bruto else None
                except ValueError:
                    cuerpo = bruto.decode("utf-8", "replace")
                peticion = {
                    "metodo": self.command,
                    "ruta": urllib.parse.unquote(partes.path),
                    "ruta_bruta": self.path,
                    "params": dict(urllib.parse.parse_qsl(partes.query, keep_blank_values=True)),
                    "cuerpo": cuerpo,
                    "cabeceras": {k.lower(): v for k, v in self.headers.items()},
                }
                with servidor.lock:
                    servidor.peticiones.append(peticion)
                try:
                    respuesta = servidor.responder(
                        self.command, partes.path, peticion["params"], cuerpo, peticion["cabeceras"]
                    )
                except Exception as e:  # pragma: no cover - ayuda de depuración
                    respuesta = (500, {"status": "error", "message": "fallo del falso: %s" % e})
                estado = respuesta[0]
                datos = respuesta[1]
                cabeceras = respuesta[2] if len(respuesta) > 2 else {}
                if isinstance(datos, (dict, list)):
                    cuerpo_salida = json.dumps(datos).encode("utf-8")
                    tipo = "application/json"
                elif isinstance(datos, bytes):
                    cuerpo_salida = datos
                    tipo = "text/plain"
                elif datos is None:
                    cuerpo_salida = b""
                    tipo = "text/plain"
                else:
                    cuerpo_salida = str(datos).encode("utf-8")
                    tipo = "text/plain"
                self.send_response(estado)
                self.send_header("Content-Type", tipo)
                self.send_header("Content-Length", str(len(cuerpo_salida)))
                for k, v in cabeceras.items():
                    self.send_header(k, v)
                self.end_headers()
                if cuerpo_salida:
                    try:
                        self.wfile.write(cuerpo_salida)
                    except (BrokenPipeError, ConnectionResetError):
                        pass

            def do_GET(self):
                self._atender()

            def do_POST(self):
                self._atender()

        self.httpd = ThreadingHTTPServer(("127.0.0.1", 0), Manejador)
        self.puerto = self.httpd.server_address[1]
        self.url = "http://127.0.0.1:%d" % self.puerto
        self.hilo = threading.Thread(
            target=self.httpd.serve_forever,
            kwargs={"poll_interval": 0.02},
            daemon=True,
        )
        self.hilo.start()

    def cerrar(self):
        self.httpd.shutdown()
        self.httpd.server_close()
        self.hilo.join(timeout=2)
