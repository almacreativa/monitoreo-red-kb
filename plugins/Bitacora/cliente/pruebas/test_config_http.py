# SPDX-License-Identifier: GPL-3.0-or-later
# Copyright (c) 2026 Alma Creativa
import json
import os
import stat
import tempfile
import time
import unittest

import ayuda

cliente = ayuda.cargar_cliente()
servidor_falso = ayuda.ServidorFalso

TOKEN_PRUEBA = "TOKENSECRETO_0123456789"


class PruebaConfiguracion(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.home = self.tmp.name

    def tearDown(self):
        self.tmp.cleanup()

    def _escribir_config(self, contenido, modo=0o600, ruta=None):
        ruta = ruta or os.path.join(self.home, ".config", "bitacora", "config")
        os.makedirs(os.path.dirname(ruta), exist_ok=True)
        with open(ruta, "w", encoding="utf-8") as fh:
            fh.write(contenido)
        os.chmod(ruta, modo)
        return ruta

    def test_desde_entorno(self):
        entorno = {
            "HOME": self.home,
            "BITACORA_URL": "http://192.0.2.10/librenms/",
            "BITACORA_TOKEN": TOKEN_PRUEBA,
        }
        config = cliente.cargar_config(entorno)
        self.assertEqual(config.url, "http://192.0.2.10/librenms")
        self.assertEqual(config.token, TOKEN_PRUEBA)

    def test_archivo_600_y_variables_preceden(self):
        self._escribir_config(
            "# comentario\n\nBITACORA_URL=http://192.0.2.20\nBITACORA_TOKEN=%s\n" % TOKEN_PRUEBA
        )
        config = cliente.cargar_config({"HOME": self.home})
        self.assertEqual(config.url, "http://192.0.2.20")
        self.assertEqual(config.token, TOKEN_PRUEBA)
        config = cliente.cargar_config({
            "HOME": self.home,
            "BITACORA_URL": "https://198.51.100.5",
        })
        self.assertEqual(config.url, "https://198.51.100.5")
        self.assertEqual(config.token, TOKEN_PRUEBA)

    def test_archivo_claves_cortas_y_ruta_explicita(self):
        ruta = os.path.join(self.home, "otra.conf")
        self._escribir_config("URL=http://203.0.113.7\nTOKEN=%s\n" % TOKEN_PRUEBA,
                              ruta=ruta)
        config = cliente.cargar_config({"HOME": self.home, "BITACORA_CONFIG": ruta})
        self.assertEqual(config.url, "http://203.0.113.7")
        self.assertEqual(config.token, TOKEN_PRUEBA)

    def test_archivo_legible_por_grupo_u_otros_se_rechaza(self):
        ruta = self._escribir_config(
            "BITACORA_URL=http://192.0.2.20\nBITACORA_TOKEN=%s\n" % TOKEN_PRUEBA, modo=0o644
        )
        with self.assertRaises(cliente.ErrorBitacora) as ctx:
            cliente.cargar_config({"HOME": self.home})
        self.assertIn("chmod 600", str(ctx.exception))
        self.assertNotIn(TOKEN_PRUEBA, str(ctx.exception))
        self.assertEqual(ctx.exception.codigo, 1)

    def test_config_explicita_inexistente(self):
        entorno = {"HOME": self.home, "BITACORA_CONFIG": os.path.join(self.home, "no-existe")}
        with self.assertRaises(cliente.ErrorBitacora) as ctx:
            cliente.cargar_config(entorno)
        self.assertIn("No existe", str(ctx.exception))

    def test_falta_url_o_token(self):
        with self.assertRaises(cliente.ErrorBitacora) as ctx:
            cliente.cargar_config({"HOME": self.home})
        self.assertIn("BITACORA_URL", str(ctx.exception))
        with self.assertRaises(cliente.ErrorBitacora) as ctx:
            cliente.cargar_config({"HOME": self.home, "BITACORA_URL": "http://192.0.2.1"})
        self.assertIn("BITACORA_TOKEN", str(ctx.exception))

    def test_url_invalida(self):
        with self.assertRaises(cliente.ErrorBitacora) as ctx:
            cliente.cargar_config({
                "HOME": self.home,
                "BITACORA_URL": "ftp://192.0.2.1",
                "BITACORA_TOKEN": TOKEN_PRUEBA,
            })
        self.assertIn("URL", str(ctx.exception))
        self.assertNotIn(TOKEN_PRUEBA, str(ctx.exception))

    def test_redactar_token_y_argumento(self):
        texto = "fallo con %s y --token=OTROSECRETO" % TOKEN_PRUEBA
        limpio = cliente.redactar(texto, TOKEN_PRUEBA)
        self.assertNotIn(TOKEN_PRUEBA, limpio)
        self.assertNotIn("OTROSECRETO", limpio)


class PruebaClienteHTTP(unittest.TestCase):
    def setUp(self):
        self.servidor = servidor_falso()
        self.token = TOKEN_PRUEBA
        self.config = cliente.Configuracion(self.servidor.url, self.token)

    def tearDown(self):
        self.servidor.cerrar()

    def test_get_eventlog_y_cabeceras(self):
        def responder(metodo, ruta, params, cuerpo, cabeceras):
            return 200, {"status": "ok", "logs": [{"event_id": 7, "type": "incidencia"}], "total": 1}

        self.servidor.responder = responder
        api = cliente.ClienteHTTP(self.config)
        logs, total = api.eventlog(host="router-1", limite=50, inicio=10)
        self.assertEqual(logs[0]["event_id"], 7)
        self.assertEqual(total, 1)
        p = self.servidor.peticiones[0]
        self.assertEqual(p["metodo"], "GET")
        self.assertEqual(p["ruta"], "/api/v0/logs/eventlog/router-1")
        self.assertEqual(p["params"]["limit"], "50")
        self.assertEqual(p["params"]["start"], "10")
        self.assertEqual(p["params"]["sortorder"], "DESC")
        self.assertEqual(p["cabeceras"]["x-auth-token"], self.token)

    def test_url_con_api_v0_no_se_duplica(self):
        config = cliente.Configuracion(self.servidor.url + "/api/v0/", self.token)
        self.servidor.responder = lambda *a: (200, {"status": "ok", "logs": [], "total": 0})
        cliente.ClienteHTTP(config).eventlog()
        self.assertEqual(self.servidor.peticiones[0]["ruta"], "/api/v0/logs/eventlog")

    def test_post_eventlog(self):
        self.servidor.responder = lambda *a: (200, {"status": "ok", "message": "recibido"})
        api = cliente.ClienteHTTP(self.config)
        api.enviar_evento("router-1", "[APERTURA #abcdef123456] corte de enlace", 4, "NUEVO")
        p = self.servidor.peticiones[0]
        self.assertEqual(p["metodo"], "POST")
        self.assertEqual(p["ruta"], "/api/v0/devices/router-1/eventlog")
        self.assertEqual(p["cabeceras"]["x-auth-token"], self.token)
        self.assertIn("application/json", p["cabeceras"]["content-type"])
        self.assertEqual(p["cuerpo"], {
            "text": "[APERTURA #abcdef123456] corte de enlace",
            "type": "incidencia",
            "severity": 4,
            "reference": "NUEVO",
        })

    def test_equipo_se_codifica_en_la_ruta(self):
        self.servidor.responder = lambda *a: (200, {"status": "ok"})
        cliente.ClienteHTTP(self.config).enviar_evento("switch raro/1", "x", 2, "INC-2026-001")
        self.assertIn("/api/v0/devices/switch%20raro%2F1/eventlog", self.servidor.peticiones[0]["ruta_bruta"])

    def test_error_http_una_linea_sin_token(self):
        def responder(metodo, ruta, params, cuerpo, cabeceras):
            return 401, {"status": "error", "message": "token inválido: %s" % TOKEN_PRUEBA}

        self.servidor.responder = responder
        with self.assertRaises(cliente.ErrorBitacora) as ctx:
            cliente.ClienteHTTP(self.config).eventlog()
        mensaje = str(ctx.exception)
        self.assertIn("HTTP 401", mensaje)
        self.assertNotIn(TOKEN_PRUEBA, mensaje)
        self.assertNotIn("\n", mensaje)

    def test_redireccion_mismo_host_se_sigue(self):
        def responder(metodo, ruta, params, cuerpo, cabeceras):
            if ruta == "/api/v0/logs/eventlog":
                return 302, None, {"Location": "/otra"}
            return 200, {"status": "ok", "logs": [{"event_id": 1}], "total": 1}

        self.servidor.responder = responder
        logs, _ = cliente.ClienteHTTP(self.config).eventlog()
        self.assertEqual(logs[0]["event_id"], 1)
        self.assertEqual(len(self.servidor.peticiones), 2)
        self.assertTrue(all(p["cabeceras"].get("x-auth-token") == self.token
                            for p in self.servidor.peticiones))

    def test_redireccion_a_otro_host_se_rechaza(self):
        otro = servidor_falso()
        try:
            otro.responder = lambda *a: (200, {"status": "ok", "logs": []})

            def responder(metodo, ruta, params, cuerpo, cabeceras):
                return 302, None, {"Location": otro.url + "/api/v0/logs/eventlog"}

            self.servidor.responder = responder
            with self.assertRaises(cliente.ErrorBitacora) as ctx:
                cliente.ClienteHTTP(self.config).eventlog()
            self.assertIn("otro host", str(ctx.exception))
            self.assertEqual(otro.peticiones, [])
        finally:
            otro.cerrar()

    def test_tiempo_de_espera_inyectable(self):
        def responder(metodo, ruta, params, cuerpo, cabeceras):
            time.sleep(0.4)
            return 200, {"status": "ok", "logs": []}

        self.servidor.responder = responder
        api = cliente.ClienteHTTP(self.config, timeout=0.05)
        with self.assertRaises(cliente.ErrorBitacora) as ctx:
            api.eventlog()
        self.assertIn("Tiempo de espera agotado", str(ctx.exception))

    def test_respuesta_no_json(self):
        self.servidor.responder = lambda *a: (200, b"<html>login</html>")
        with self.assertRaises(cliente.ErrorBitacora) as ctx:
            cliente.ClienteHTTP(self.config).eventlog()
        self.assertIn("no JSON", str(ctx.exception))

    def test_respuesta_vacia_en_get_es_error(self):
        self.servidor.responder = lambda *a: (200, None)
        with self.assertRaises(cliente.ErrorBitacora) as ctx:
            cliente.ClienteHTTP(self.config).eventlog()
        self.assertIn("vacía", str(ctx.exception))


class PruebaAyudaYVersion(unittest.TestCase):
    def test_version(self):
        r = ayuda.ejecutar_cliente(["--version"])
        self.assertEqual(r.returncode, 0)
        self.assertEqual(r.stdout.strip(), "bitacora 0.3.0")

    def test_ayuda_en_espanol(self):
        r = ayuda.ejecutar_cliente(["--help"])
        self.assertEqual(r.returncode, 0)
        self.assertIn("uso:", r.stdout)
        self.assertIn("argumentos posicionales", r.stdout)
        self.assertIn("opciones", r.stdout)
        for nombre in ("abrir", "nota", "cerrar", "listar", "ver", "estado"):
            self.assertIn(nombre, r.stdout)
        self.assertNotIn("show this help", r.stdout)
        self.assertNotIn("positional arguments", r.stdout)

    def test_ayuda_de_listar_menciona_purga(self):
        r = ayuda.ejecutar_cliente(["listar", "--help"])
        self.assertEqual(r.returncode, 0)
        ayuda_plana = " ".join(r.stdout.split())
        self.assertIn("~30 días", ayuda_plana)
        self.assertIn("no purgado", ayuda_plana)

    def test_token_por_argumento_no_se_acepta_ni_se_muestra(self):
        r = ayuda.ejecutar_cliente(["listar", "--token", "SECRETO_ARGUMENTO"])
        self.assertEqual(r.returncode, 2)
        self.assertNotIn("SECRETO_ARGUMENTO", r.stdout + r.stderr)
        self.assertEqual(len(r.stderr.strip().splitlines()), 1)

        r = ayuda.ejecutar_cliente(["listar", "--token=SECRETO_ARGUMENTO"])
        self.assertEqual(r.returncode, 2)
        self.assertNotIn("SECRETO_ARGUMENTO", r.stdout + r.stderr)

    def test_validacion_local_antes_de_configuracion(self):
        entorno = ayuda.entorno_limpio(home="/nonexistent")
        r = ayuda.ejecutar_cliente(["nota", "MALO", "-e", "router-1", "texto"], entorno=entorno)
        self.assertEqual(r.returncode, 2)
        self.assertEqual(len(r.stderr.strip().splitlines()), 1)
        self.assertIn("Código inválido", r.stderr)
        r = ayuda.ejecutar_cliente(
            ["cerrar", "INC-2026-010", "--causa", "inventada", "-e", "router-1", "texto"],
            entorno=entorno,
        )
        self.assertEqual(r.returncode, 2)
        self.assertIn("Causa desconocida", r.stderr)

    def test_token_de_archivo_no_aparece_en_error_de_argumentos(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        ruta = os.path.join(tmp.name, "config")
        with open(ruta, "w", encoding="utf-8") as fh:
            fh.write("BITACORA_URL=http://192.0.2.1\nBITACORA_TOKEN=%s\n" % TOKEN_PRUEBA)
        os.chmod(ruta, 0o600)
        r = ayuda.ejecutar_cliente(
            ["listar", "--desconocido", TOKEN_PRUEBA],
            entorno=ayuda.entorno_limpio(extra={"BITACORA_CONFIG": ruta}, home="/nonexistent"),
        )
        self.assertEqual(r.returncode, 2)
        self.assertNotIn(TOKEN_PRUEBA, r.stdout + r.stderr)
        self.assertEqual(len(r.stderr.strip().splitlines()), 1)

    def test_error_de_config_en_una_linea_sin_traceback(self):
        r = ayuda.ejecutar_cliente(["listar"], entorno=ayuda.entorno_limpio(home="/nonexistent"))
        self.assertEqual(r.returncode, 1)
        self.assertEqual(len(r.stderr.strip().splitlines()), 1)
        self.assertNotIn("Traceback", r.stderr)


if __name__ == "__main__":
    unittest.main()
