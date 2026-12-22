# SPDX-License-Identifier: GPL-3.0-or-later
# Copyright (c) 2026 Alma Creativa
import datetime
import io
import json
import os
import socket
import tempfile
import time
import unittest

import ayuda
from simulador import LibreNMSFalso, ServicioLecturaFalso, TOKEN_SIMULADO

cliente = ayuda.cargar_cliente()
TOKEN = TOKEN_SIMULADO


def elemento(codigo, estado="abierto", abierto="2026-12-03 08:00:00",
             titulo="enlace caído", equipos=None, causa=None, cerrado=None,
             segundos=None, intervalos=None, n_entradas=1):
    if intervalos is None:
        intervalos = [[abierto, cerrado]] if estado == "cerrado" else [[abierto, None]]
    return {
        "codigo": codigo,
        "titulo": titulo,
        "estado": estado,
        "abierto": abierto,
        "cerrado": cerrado,
        "causa": causa,
        "segundos": segundos,
        "intervalos": intervalos,
        "equipos": equipos if equipos is not None else [{"id": 11, "nombre": "router-1"}],
        "n_entradas": n_entradas,
        "alertas_congeladas": False,
        "alertas_sin_recuperar": False,
    }


def entrada(fecha, accion, texto, causa=None, clave="abcdef123456",
            usuario="operador", equipos=None, eventos=None, ident=1):
    return {
        "fecha": fecha,
        "accion": accion,
        "causa": causa,
        "texto": texto,
        "usuario": usuario,
        "origen": "api",
        "clave": clave,
        "equipos": equipos if equipos is not None else [{"id": 11, "nombre": "router-1"}],
        "eventos": eventos if eventos is not None else [101],
        "id": ident,
        "registrada": fecha,
    }


class BaseServicio(unittest.TestCase):
    def setUp(self):
        self.eventlog = LibreNMSFalso()
        self.servicio = ServicioLecturaFalso()
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.addCleanup(self.eventlog.cerrar)
        self.addCleanup(self.servicio.cerrar)

    def _entorno(self, servicio=True, extra=None):
        entorno = {
            "HOME": self.tmp.name,
            "BITACORA_URL": self.eventlog.url,
            "BITACORA_TOKEN": TOKEN,
        }
        if servicio:
            entorno["BITACORA_API_URL"] = self.servicio.url
        if extra:
            entorno.update(extra)
        return entorno

    def _main(self, argv, entorno=None, timeout_servicio=None, servicio=None):
        salida, error = io.StringIO(), io.StringIO()
        codigo = cliente.main(
            argv,
            entorno=entorno if entorno is not None else self._entorno(),
            entrada=io.StringIO(""),
            salida=salida,
            error=error,
            timeout_servicio=timeout_servicio,
        )
        texto, errores = salida.getvalue(), error.getvalue()
        self.assertNotIn(TOKEN, texto)
        self.assertNotIn(TOKEN, errores)
        return codigo, texto, errores

    def _poblar_eventlog(self):
        self.eventlog._nueva_fila(11, "router-1", {
            "text": "[APERTURA #aaaaaaaa] respaldo eventlog",
            "type": "incidencia",
            "severity": 4,
            "reference": "INC-2026-900",
        })


class PruebaListarServicio(BaseServicio):
    def setUp(self):
        super().setUp()
        base = datetime.datetime(2026, 12, 3, 0, 0, 0)
        for i in range(1, 211):
            codigo = "INC-2026-%03d" % i
            fecha = (base + datetime.timedelta(minutes=i)).strftime("%Y-%m-%d %H:%M:%S")
            if i <= 205:
                self.servicio.agregar(elemento(
                    codigo, estado="abierto", abierto=fecha, titulo="titulo %d" % i
                ))
            else:
                self.servicio.agregar(elemento(
                    codigo, estado="cerrado", abierto=fecha,
                    cerrado=fecha, causa="Hardware", segundos=60,
                    titulo="titulo %d" % i,
                    intervalos=[[fecha, fecha]],
                ))

    def test_listar_abiertos_dos_paginas(self):
        codigo, salida, error = self._main(["listar"])
        self.assertEqual(codigo, 0)
        self.assertEqual(len(self.servicio.peticiones), 2)
        p1, p2 = self.servicio.peticiones
        self.assertEqual(p1["ruta"], "/incidentes")
        self.assertEqual(p1["params"], {"estado": "abierto", "por_pagina": "200", "pagina": "1"})
        self.assertEqual(p2["params"], {"estado": "abierto", "por_pagina": "200", "pagina": "2"})
        self.assertEqual(p1["cabeceras"]["x-auth-token"], TOKEN)
        self.assertEqual(self.eventlog.peticiones, [])
        lineas = salida.strip().splitlines()
        self.assertEqual(len(lineas), 205)
        self.assertIn("INC-2026-001", salida)
        self.assertNotIn("INC-2026-206", salida)
        self.assertIn("Alcance:", error)
        self.assertIn("almacén", error)
        self.assertNotIn("eventlog", error)
        self.assertEqual(len(error.strip().splitlines()), 1)

    def test_listar_todos_json_dos_paginas_sin_estado(self):
        codigo, salida, error = self._main(["listar", "--todos", "--json"])
        self.assertEqual(codigo, 0)
        self.assertEqual(len(self.servicio.peticiones), 2)
        for p in self.servicio.peticiones:
            self.assertNotIn("estado", p["params"])
            self.assertEqual(p["params"]["por_pagina"], "200")
        self.assertEqual([p["params"]["pagina"] for p in self.servicio.peticiones], ["1", "2"])
        datos = json.loads(salida)
        self.assertEqual(len(datos), 210)
        self.assertEqual(datos[0]["codigo"], "INC-2026-210")
        self.assertEqual(datos[0]["estado"], "cerrado")
        self.assertEqual(datos[-1]["codigo"], "INC-2026-001")
        self.assertEqual(datos[-1]["estado"], "abierto")
        self.assertEqual(set(datos[0].keys()), {
            "codigo", "titulo", "estado", "abierto", "cerrado", "causa",
            "segundos", "intervalos", "equipos", "n_entradas",
        })
        self.assertNotIn("entradas", datos[0])
        self.assertIn("Alcance:", error)

    def test_avisos_del_servicio_a_stderr_y_redactados(self):
        self.servicio.avisos = [
            "INC-2026-099: no se pudo leer el archivo; se omite",
            "detalle con %s" % TOKEN,
        ]
        codigo, salida, error = self._main(["listar"])
        self.assertEqual(codigo, 0)
        self.assertIn("INC-2026-099: no se pudo leer el archivo; se omite", error)
        self.assertIn("[token]", error)
        self.assertNotIn("INC-2026-099: no se pudo leer", salida)

    def test_listar_json_por_subproceso_con_servicio(self):
        r = ayuda.ejecutar_cliente(["listar", "--json"], entorno=self._entorno())
        self.assertEqual(r.returncode, 0, r.stderr)
        self.assertEqual(len(json.loads(r.stdout)), 205)
        self.assertEqual(self.eventlog.peticiones, [])
        self.assertNotIn(TOKEN, r.stdout + r.stderr)

    def test_tope_de_paginas(self):
        def responder(metodo, ruta, params, cabeceras):
            if ruta != "/incidentes":
                return None
            return 200, {
                "total": 10, "pagina": int(params.get("pagina") or 1),
                "por_pagina": 1,
                "incidentes": [elemento("INC-2026-%03d" % int(params.get("pagina") or 1))],
                "avisos": [],
            }

        self.servicio.forzar = responder
        anterior = cliente.TOPE_PAGINAS
        cliente.TOPE_PAGINAS = 2
        try:
            codigo, _, _ = self._main(["listar"])
        finally:
            cliente.TOPE_PAGINAS = anterior
        self.assertEqual(codigo, 0)
        self.assertEqual(len(self.servicio.peticiones), 2)


class PruebaVerServicio(BaseServicio):
    def setUp(self):
        super().setUp()
        self.servicio.agregar(
            elemento("INC-2026-001", n_entradas=2, titulo="enlace caído"),
            entradas=[
                entrada("2026-12-03 08:00:00", "apertura", "enlace caído",
                        clave="aaaaaaaa", ident=1),
                entrada("2026-12-03 08:05:00", "nota", "revisando <5 ms",
                        clave="bbbbbbbb", ident=2, eventos=[102]),
            ],
        )
        self.servicio.agregar(
            elemento("INC-2026-002", estado="cerrado", abierto="2026-12-02 10:00:00",
                     cerrado="2026-12-02 10:30:00", causa="Hardware", segundos=1800,
                     titulo="disco lleno", n_entradas=2,
                     equipos=[{"id": 21, "nombre": "switch-1"}]),
            entradas=[
                entrada("2026-12-02 10:00:00", "apertura", "disco lleno",
                        clave="cccccccc", equipos=[{"id": 21, "nombre": "switch-1"}]),
                entrada("2026-12-02 10:30:00", "cierre", "cambiado", causa="Hardware",
                        clave="dddddddd", equipos=[{"id": 21, "nombre": "switch-1"}]),
            ],
        )

    def test_ver_texto(self):
        codigo, salida, error = self._main(["ver", "INC-2026-001"])
        self.assertEqual(codigo, 0)
        self.assertEqual(len(self.servicio.peticiones), 1)
        p = self.servicio.peticiones[0]
        self.assertEqual(p["ruta"], "/incidentes/INC-2026-001")
        self.assertEqual(p["cabeceras"]["x-auth-token"], TOKEN)
        self.assertEqual(self.eventlog.peticiones, [])
        self.assertIn("INC-2026-001 — abierto", salida)
        self.assertIn("Título: enlace caído", salida)
        self.assertIn("Entradas: 2", salida)
        self.assertIn("APERTURA", salida)
        self.assertIn("NOTA", salida)
        self.assertIn("router-1", salida)
        self.assertEqual(error, "")

    def test_ver_json(self):
        codigo, salida, _ = self._main(["ver", "inc-2026-001", "--json"])
        self.assertEqual(codigo, 0)
        self.assertEqual(self.servicio.peticiones[0]["ruta"], "/incidentes/INC-2026-001")
        datos = json.loads(salida)
        self.assertEqual(datos["codigo"], "INC-2026-001")
        self.assertEqual(datos["estado"], "abierto")
        self.assertEqual(datos["n_entradas"], 2)
        self.assertEqual([e["accion"] for e in datos["entradas"]], ["apertura", "nota"])
        self.assertEqual(datos["entradas"][1]["texto"], "revisando <5 ms")
        self.assertEqual(set(datos["entradas"][0].keys()), {
            "fecha", "accion", "causa", "texto", "usuario", "clave", "equipos", "eventos",
        })
        self.assertEqual(set(datos.keys()), {
            "codigo", "titulo", "estado", "abierto", "cerrado", "causa",
            "segundos", "intervalos", "equipos", "n_entradas", "entradas",
        })

    def test_ver_cerrado_texto_y_json(self):
        codigo, salida, _ = self._main(["ver", "INC-2026-002"])
        self.assertEqual(codigo, 0)
        self.assertIn("INC-2026-002 — cerrado", salida)
        self.assertIn("Duración: 30 min", salida)
        self.assertIn("Causa: Hardware", salida)
        self.assertIn("CIERRE · causa: Hardware", salida)
        codigo, salida, _ = self._main(["ver", "INC-2026-002", "--json"])
        self.assertEqual(codigo, 0)
        datos = json.loads(salida)
        self.assertEqual(datos["causa"], "Hardware")
        self.assertEqual(datos["segundos"], 1800)
        self.assertEqual(datos["cerrado"], "2026-12-02 10:30:00")

    def test_ver_sin_resumen_deriva_del_archivo(self):
        self.servicio.indice.pop("INC-2026-002")
        codigo, salida, _ = self._main(["ver", "INC-2026-002", "--json"])
        self.assertEqual(codigo, 0)
        datos = json.loads(salida)
        self.assertEqual(datos["estado"], "cerrado")
        self.assertEqual(datos["causa"], "Hardware")
        self.assertEqual(datos["segundos"], 1800)
        self.assertEqual(datos["abierto"], "2026-12-02 10:00:00")
        self.assertEqual(datos["equipos"], [{"id": 21, "nombre": "switch-1"}])
        self.assertEqual(datos["n_entradas"], 2)

    def test_ver_404_sin_caida(self):
        codigo, _, error = self._main(["ver", "INC-2026-404"])
        self.assertEqual(codigo, 1)
        self.assertIn("No se encontró INC-2026-404 en el almacén", error)
        self.assertEqual(len(error.strip().splitlines()), 1)
        self.assertEqual(self.eventlog.peticiones, [])


class PruebaErroresYServicio(BaseServicio):
    def test_401_salida_1_sin_caida(self):
        self.servicio.forzar = lambda *a: (401, {"error": "token malo: %s" % TOKEN})
        codigo, _, error = self._main(["listar"])
        self.assertEqual(codigo, 1)
        self.assertIn("rechazó el token (401)", error)
        self.assertNotIn("eventlog", error)
        self.assertEqual(self.eventlog.peticiones, [])

    def test_403_salida_1_sin_caida_en_ver(self):
        self.servicio.forzar = lambda *a: (403, {"error": "sin permiso"})
        codigo, _, error = self._main(["ver", "INC-2026-001"])
        self.assertEqual(codigo, 1)
        self.assertIn("rechazó el token (403)", error)
        self.assertNotIn("eventlog", error)
        self.assertEqual(self.eventlog.peticiones, [])

    def test_503_aviso_y_eventlog(self):
        self._poblar_eventlog()
        self.servicio.forzar = lambda *a: (503, {"error": "El almacén no está disponible"})
        codigo, salida, error = self._main(["listar"])
        self.assertEqual(codigo, 0)
        self.assertIn("Servicio de lectura no disponible", error)
        self.assertIn("503", error)
        self.assertIn("se usa el eventlog", error)
        self.assertIn("INC-2026-900", salida)
        self.assertTrue(self.eventlog.peticiones)

    def test_ver_503_aviso_y_eventlog(self):
        self._poblar_eventlog()
        self.servicio.forzar = lambda *a: (503, {"error": "El almacén no está disponible"})
        codigo, salida, error = self._main(["ver", "INC-2026-900"])
        self.assertEqual(codigo, 0)
        self.assertIn("Servicio de lectura no disponible", error)
        self.assertIn("INC-2026-900 — abierto", salida)

    def test_puerto_cerrado_aviso_y_eventlog(self):
        self._poblar_eventlog()
        s = socket.socket()
        s.bind(("127.0.0.1", 0))
        puerto = s.getsockname()[1]
        s.close()
        entorno = self._entorno(extra={"BITACORA_API_URL": "http://127.0.0.1:%d" % puerto})
        codigo, salida, error = self._main(["listar"], entorno=entorno)
        self.assertEqual(codigo, 0)
        self.assertIn("Servicio de lectura no disponible", error)
        self.assertIn("se usa el eventlog", error)
        self.assertIn("INC-2026-900", salida)

    def test_timeout_inyectable_aviso_y_eventlog(self):
        self._poblar_eventlog()

        def lento(metodo, ruta, params, cabeceras):
            time.sleep(0.4)
            return 200, {"total": 0, "pagina": 1, "por_pagina": 200,
                         "incidentes": [], "avisos": []}

        self.servicio.forzar = lento
        codigo, salida, error = self._main(["listar"], timeout_servicio=0.05)
        self.assertEqual(codigo, 0)
        self.assertIn("Servicio de lectura no disponible", error)
        self.assertIn("tiempo de espera agotado", error)
        self.assertIn("se usa el eventlog", error)
        self.assertIn("INC-2026-900", salida)

    def test_json_invalido_cae_al_eventlog(self):
        self._poblar_eventlog()
        self.servicio.forzar = lambda *a: (200, b"<html>no es json</html>")
        codigo, salida, error = self._main(["listar"])
        self.assertEqual(codigo, 0)
        self.assertIn("no es JSON válido", error)
        self.assertIn("se usa el eventlog", error)
        self.assertIn("INC-2026-900", salida)

    def test_400_y_500_error_con_mensaje_y_sin_caida(self):
        self.servicio.forzar = lambda *a: (400, {"error": "Parámetro inválido"})
        codigo, _, error = self._main(["listar"])
        self.assertEqual(codigo, 1)
        self.assertIn("Parámetro inválido", error)
        self.assertEqual(self.eventlog.peticiones, [])

        self.servicio.forzar = lambda *a: (500, {"error": "Archivo dañado"})
        codigo, _, error = self._main(["listar"])
        self.assertEqual(codigo, 1)
        self.assertIn("Archivo dañado", error)
        self.assertEqual(self.eventlog.peticiones, [])
        self.assertNotIn("eventlog", error)

    def test_token_redactado_en_avisos_y_errores_del_servicio(self):
        self.servicio.forzar = lambda *a: (400, {"error": "fallo con %s" % TOKEN})
        codigo, _, error = self._main(["listar"])
        self.assertEqual(codigo, 1)
        self.assertIn("respondió 400", error)
        self.assertIn("[token]", error)
        self.assertNotIn(TOKEN, error)
        self.servicio.avisos = ["aviso con %s" % TOKEN]
        self.servicio.forzar = None
        self.servicio.agregar(elemento("INC-2026-001"))
        codigo, _, error = self._main(["listar"])
        self.assertEqual(codigo, 0)
        self.assertIn("[token]", error)
        self.assertNotIn(TOKEN, error)

    def test_sin_api_url_como_100_y_cero_peticiones_al_servicio(self):
        self._poblar_eventlog()
        codigo, salida, error = self._main(["listar"], entorno=self._entorno(servicio=False))
        self.assertEqual(codigo, 0)
        self.assertIn("INC-2026-900", salida)
        self.assertIn("eventlog", error)
        self.assertIn("Alcance:", error)
        self.assertEqual(self.servicio.peticiones, [])
        self.assertTrue(self.eventlog.peticiones)

    def test_api_url_invalida_error_de_configuracion(self):
        entorno = self._entorno(extra={"BITACORA_API_URL": "ftp://192.0.2.1"})
        codigo, _, error = self._main(["listar"], entorno=entorno)
        self.assertEqual(codigo, 1)
        self.assertIn("BITACORA_API_URL", error)
        self.assertIn("http(s)", error)
        self.assertNotIn("Traceback", error)
        self.assertEqual(self.eventlog.peticiones, [])
        self.assertEqual(self.servicio.peticiones, [])

    def test_url_desde_archivo_de_configuracion(self):
        self.servicio.agregar(elemento("INC-2026-001", titulo="enlace caído"))
        ruta = os.path.join(self.tmp.name, ".config", "bitacora", "config")
        os.makedirs(os.path.dirname(ruta), exist_ok=True)
        with open(ruta, "w", encoding="utf-8") as fh:
            fh.write(
                "BITACORA_URL=%s\nBITACORA_TOKEN=%s\nAPI_URL=%s\n"
                % (self.eventlog.url, TOKEN, self.servicio.url)
            )
        os.chmod(ruta, 0o600)
        codigo, salida, _ = self._main(["listar"], entorno={"HOME": self.tmp.name})
        self.assertEqual(codigo, 0)
        self.assertIn("INC-2026-001", salida)
        self.assertTrue(self.servicio.peticiones)
        self.assertEqual(self.eventlog.peticiones, [])

    def test_redireccion_a_otro_host_no_envia_token(self):
        otro = ayuda.ServidorFalso()
        self.addCleanup(otro.cerrar)
        otro.responder = lambda *a: (200, {"total": 0, "incidentes": [], "avisos": []})
        self.servicio.forzar = lambda *a: (302, None, {"Location": otro.url + "/incidentes"})
        codigo, _, error = self._main(["listar"])
        self.assertEqual(codigo, 1)
        self.assertEqual(otro.peticiones, [])
        self.assertIn("otro host", error)
        self.assertEqual(self.eventlog.peticiones, [])


class PruebaConfiguracionApiUrl(unittest.TestCase):
    def test_api_url_desde_entorno_y_archivo(self):
        config = cliente.cargar_config({
            "HOME": "/nonexistent",
            "BITACORA_URL": "http://192.0.2.10/",
            "BITACORA_TOKEN": TOKEN,
            "BITACORA_API_URL": "http://192.0.2.20:8022/",
        })
        self.assertEqual(config.api_url, "http://192.0.2.20:8022")
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        ruta = os.path.join(tmp.name, "config")
        with open(ruta, "w", encoding="utf-8") as fh:
            fh.write(
                "URL=http://192.0.2.10\nTOKEN=%s\nBITACORA_API_URL=http://192.0.2.21:8022\n" % TOKEN
            )
        os.chmod(ruta, 0o600)
        config = cliente.cargar_config({"HOME": tmp.name, "BITACORA_CONFIG": ruta})
        self.assertEqual(config.api_url, "http://192.0.2.21:8022")

    def test_entorno_completo_no_lee_el_archivo(self):
        # Como en 1.0.0: con URL y token en el entorno, el archivo no se lee
        # (ni su control de permisos); API_URL del archivo no se toma.
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        ruta = os.path.join(tmp.name, "config")
        with open(ruta, "w", encoding="utf-8") as fh:
            fh.write("API_URL=http://192.0.2.21:8022\n")
        os.chmod(ruta, 0o644)
        config = cliente.cargar_config({
            "HOME": tmp.name,
            "BITACORA_CONFIG": ruta,
            "BITACORA_URL": "http://192.0.2.10",
            "BITACORA_TOKEN": TOKEN,
        })
        self.assertIsNone(config.api_url)

    def test_sin_api_url_es_none(self):
        config = cliente.cargar_config({
            "HOME": "/nonexistent",
            "BITACORA_URL": "http://192.0.2.10",
            "BITACORA_TOKEN": TOKEN,
        })
        self.assertIsNone(config.api_url)

    def test_api_url_invalida(self):
        for mala in ("ftp://192.0.2.1", "no-es-url", "http://"):
            with self.assertRaises(cliente.ErrorBitacora) as ctx:
                cliente.cargar_config({
                    "HOME": "/nonexistent",
                    "BITACORA_URL": "http://192.0.2.10",
                    "BITACORA_TOKEN": TOKEN,
                    "BITACORA_API_URL": mala,
                })
            self.assertIn("BITACORA_API_URL", str(ctx.exception))
            self.assertNotIn(TOKEN, str(ctx.exception))


if __name__ == "__main__":
    unittest.main()
