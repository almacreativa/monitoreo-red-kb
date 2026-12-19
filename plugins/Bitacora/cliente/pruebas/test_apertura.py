# SPDX-License-Identifier: GPL-3.0-or-later
# Copyright (c) 2026 Alma Creativa
import contextlib
import io
import re
import unittest

import ayuda
from simulador import LibreNMSFalso, TOKEN_SIMULADO

cliente = ayuda.cargar_cliente()


class RelojFalso:
    def __init__(self):
        self.ahora = 0.0
        self.dormidas = []

    def reloj(self):
        return self.ahora

    def dormir(self, segundos):
        self.dormidas.append(segundos)
        self.ahora += segundos


def correr(argv, sim, reloj=None, dormir=None, entrada="", entorno_extra=None):
    entorno = {
        "HOME": "/nonexistent",
        "BITACORA_URL": sim.url,
        "BITACORA_TOKEN": TOKEN_SIMULADO,
    }
    if entorno_extra:
        entorno.update(entorno_extra)
    salida, error = io.StringIO(), io.StringIO()
    codigo = cliente.main(
        argv, entorno=entorno, entrada=io.StringIO(entrada),
        salida=salida, error=error, reloj=reloj, dormir=dormir,
    )
    return codigo, salida.getvalue(), error.getvalue()


def posts(sim):
    return [p for p in sim.servidor.peticiones if p["metodo"] == "POST"]


def gets(sim):
    return [p for p in sim.servidor.peticiones if p["metodo"] == "GET"]


def clave_de_texto(texto):
    m = re.search(r"#([A-Za-z0-9_-]{6,40})", texto)
    return m.group(1) if m else None


def clave_de_salida(texto):
    m = re.search(r"clave:\s*([A-Za-z0-9_-]{6,40})", texto)
    return m.group(1) if m else None


class PruebaValidaciones(unittest.TestCase):
    def test_texto_valido_limpia_sin_strip_tags(self):
        self.assertEqual(cliente.validar_texto("  latencia <5 ms \r\n"), "latencia <5 ms")
        self.assertEqual(cliente.validar_texto("a\x00b\x07c\nd\te"), "abc\nd\te")
        self.assertEqual(cliente.validar_texto("a\rb\r\nc"), "ab\nc")
        self.assertEqual(len(cliente.validar_texto("x" * 500)), 500)
        with self.assertRaises(cliente.ErrorUso):
            cliente.validar_texto("x" * 501)
        with self.assertRaises(cliente.ErrorUso):
            cliente.validar_texto("   \n\t ")
        with self.assertRaises(cliente.ErrorUso):
            cliente.validar_texto("")

    def test_causas_por_clave_y_etiqueta(self):
        for clave_causa, etiqueta in cliente.CAUSAS.items():
            self.assertEqual(cliente.resolver_causa(clave_causa), etiqueta)
            self.assertEqual(cliente.resolver_causa(etiqueta), etiqueta)
            self.assertEqual(cliente.resolver_causa(etiqueta.upper()), etiqueta)
            self.assertEqual(cliente.resolver_causa("  " + etiqueta + "  "), etiqueta)
        self.assertEqual(cliente.resolver_causa("energia"), "Energía")
        self.assertEqual(cliente.resolver_causa("Energía"), "Energía")
        self.assertEqual(cliente.resolver_causa("configuracion"), "Configuración")
        self.assertEqual(cliente.resolver_causa("Fibra / enlace"), "Fibra / enlace")
        with self.assertRaises(cliente.ErrorUso):
            cliente.resolver_causa("inventada")

    def test_mensajes_canonicos(self):
        self.assertEqual(
            cliente.construir_mensaje("apertura", None, "corte <5 ms", "abc123"),
            "[APERTURA #abc123] corte <5 ms",
        )
        self.assertEqual(
            cliente.construir_mensaje("nota", None, "hola", "abc123"),
            "[NOTA #abc123] hola",
        )
        self.assertEqual(
            cliente.construir_mensaje("cierre", "Energía", "listo", "abc123"),
            "[CIERRE · causa: Energía #abc123] listo",
        )

    def test_codigos_y_claves(self):
        self.assertEqual(cliente.validar_codigo("inc-2026-001"), "INC-2026-001")
        for malo in ("INC-26-001", "INC-2026-1", "INC-2026-000000", "FOO"):
            with self.assertRaises(cliente.ErrorUso):
                cliente.validar_codigo(malo)
        self.assertEqual(cliente.validar_clave("abc123"), "abc123")
        self.assertEqual(cliente.validar_clave("A" * 40), "A" * 40)
        for malo in ("abc12", "A" * 41, "con espacio", "acentuación", ""):
            with self.assertRaises(cliente.ErrorUso):
                cliente.validar_clave(malo)

    def test_clave_generada_valida(self):
        for _ in range(20):
            clave = cliente.generar_clave()
            self.assertRegex(clave, r"^[A-Za-z0-9_-]{6,40}$")

    def test_cerrar_exige_causa(self):
        parser = cliente.crear_parser()
        with contextlib.redirect_stderr(io.StringIO()):
            with self.assertRaises(SystemExit):
                parser.parse_args(["cerrar", "INC-2026-001", "texto"])


class PruebaAbrir(unittest.TestCase):
    def test_abrir_un_equipo_imprime_codigo(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        codigo, salida, error = correr(
            ["abrir", "-e", "router-1", "corte de enlace <5 ms"], sim
        )
        self.assertEqual(codigo, 0, error)
        self.assertEqual(error, "")
        self.assertEqual(salida, "INC-2026-001\n")
        envios = posts(sim)
        self.assertEqual(len(envios), 1)
        cuerpo = envios[0]["cuerpo"]
        self.assertEqual(cuerpo["type"], "incidencia")
        self.assertEqual(cuerpo["severity"], 4)
        self.assertEqual(cuerpo["reference"], "NUEVO")
        self.assertRegex(cuerpo["text"], r"^\[APERTURA #[A-Za-z0-9_-]{6,40}\] corte de enlace <5 ms$")
        self.assertEqual(envios[0]["ruta"], "/api/v0/devices/router-1/eventlog")
        self.assertEqual(envios[0]["cabeceras"]["x-auth-token"], TOKEN_SIMULADO)
        self.assertNotIn(TOKEN_SIMULADO, salida + error)

    def test_abrir_varios_equipos_misma_clave_y_mismo_codigo(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        codigo, salida, error = correr(
            ["abrir", "-e", "router-1", "-e", "router-2", "enlace caído"], sim
        )
        self.assertEqual(codigo, 0, error)
        self.assertEqual(salida.strip(), "INC-2026-001")
        envios = posts(sim)
        self.assertEqual(len(envios), 2)
        claves = [clave_de_texto(p["cuerpo"]["text"]) for p in envios]
        self.assertEqual(claves[0], claves[1])
        self.assertEqual({p["cuerpo"]["reference"] for p in envios}, {"NUEVO"})
        self.assertEqual({f["reference"] for f in sim.filas}, {"INC-2026-001"})
        self.assertEqual({f["device_id"] for f in sim.filas}, {11, 12})

    def test_equipos_repetidos_se_deduplican(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        codigo, _, _ = correr(
            ["abrir", "-e", "router-1", "-e", "ROUTER-1", "-e", "router-2", "texto"], sim
        )
        self.assertEqual(codigo, 0)
        self.assertEqual(len(posts(sim)), 2)

    def test_clave_explicita(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        codigo, salida, _ = correr(
            ["abrir", "-e", "router-1", "--clave", "miClave_123", "texto"], sim
        )
        self.assertEqual(codigo, 0)
        self.assertEqual(salida.strip(), "INC-2026-001")
        self.assertEqual(
            posts(sim)[0]["cuerpo"]["text"], "[APERTURA #miClave_123] texto"
        )

    def test_texto_por_stdin_y_limpieza(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        codigo, _, error = correr(
            ["abrir", "-e", "router-1", "--espera", "0", "-"], sim,
            entrada="  línea 1\r\nlínea 2 <b> \t\x07\n",
        )
        self.assertEqual(codigo, 3, error)
        texto = posts(sim)[0]["cuerpo"]["text"]
        self.assertTrue(texto.endswith("] línea 1\nlínea 2 <b>"), repr(texto))

    def test_texto_por_stdin_por_subproceso(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        entorno = ayuda.entorno_limpio(extra={
            "BITACORA_URL": sim.url,
            "BITACORA_TOKEN": TOKEN_SIMULADO,
        }, home="/nonexistent")
        r = ayuda.ejecutar_cliente(
            ["abrir", "-e", "router-1", "--espera", "0", "-"],
            entorno=entorno, texto_entrada="desde stdin <5 ms\n",
        )
        self.assertEqual(r.returncode, 3, r.stderr)
        texto = posts(sim)[0]["cuerpo"]["text"]
        self.assertTrue(texto.endswith("] desde stdin <5 ms"), repr(texto))

    def test_validacion_local_no_envia_nada(self):
        sim = LibreNMSFalso()
        self.addCleanup(sim.cerrar)
        casos = [
            (["abrir", "texto"], 2),
            (["abrir", "-e", "router-1", ""], 2),
            (["abrir", "-e", "router-1", "   "], 2),
            (["abrir", "-e", "router-1", "x" * 501], 2),
            (["abrir", "-e", "router-1", "--clave", "abc", "texto"], 2),
            (["abrir", "-e", "router-1", "--espera", "-1", "texto"], 2),
            (["abrir", "-e", "router-1", "--espera", "nan", "texto"], 2),
            (["abrir", "-e", "router-1", "--espera", "inf", "texto"], 2),
        ]
        for argv, esperado in casos:
            codigo, salida, error = correr(argv, sim)
            self.assertEqual(codigo, esperado, (argv, error))
            self.assertEqual(salida, "")
            self.assertEqual(len(error.strip().splitlines()), 1, argv)
            self.assertNotIn("Traceback", error)
        self.assertEqual(sim.servidor.peticiones, [])

    def test_espera_cero_no_consulta(self):
        sim = LibreNMSFalso(retraso_ingesta=None)
        self.addCleanup(sim.cerrar)
        codigo, salida, error = correr(
            ["abrir", "-e", "router-1", "--espera", "0", "texto"], sim
        )
        self.assertEqual(codigo, 3)
        self.assertEqual(error, "")
        self.assertIn("No se esperó el código (--espera 0)", salida)
        self.assertIn("bitacora estado ", salida)
        self.assertEqual(len(posts(sim)), 1)
        self.assertEqual(len(gets(sim)), 0)
        clave = clave_de_salida(salida)
        self.assertIsNotNone(clave)
        self.assertEqual(clave, clave_de_texto(posts(sim)[0]["cuerpo"]["text"]))

    def test_espera_agotada_con_reloj_inyectado(self):
        sim = LibreNMSFalso(retraso_ingesta=None)
        self.addCleanup(sim.cerrar)
        reloj = RelojFalso()
        codigo, salida, error = correr(
            ["abrir", "-e", "router-1", "--espera", "5", "texto"], sim,
            reloj=reloj.reloj, dormir=reloj.dormir,
        )
        self.assertEqual(codigo, 3)
        self.assertEqual(error, "")
        self.assertIn("Se agotó la espera de 5 s", salida)
        self.assertNotIn("INC-", salida)
        self.assertEqual(reloj.dormidas, [2.0, 2.0, 1.0])
        self.assertEqual(reloj.ahora, 5.0)
        self.assertEqual(len(gets(sim)), 4)
        clave = clave_de_salida(salida)
        self.assertEqual(clave, clave_de_texto(posts(sim)[0]["cuerpo"]["text"]))
        self.assertIn("bitacora estado " + clave, salida)

    def test_espera_encuentra_codigo_tras_ingesta(self):
        sim = LibreNMSFalso(retraso_ingesta=2)
        self.addCleanup(sim.cerrar)
        reloj = RelojFalso()
        codigo, salida, error = correr(
            ["abrir", "-e", "router-1", "--espera", "10", "texto"], sim,
            reloj=reloj.reloj, dormir=reloj.dormir,
        )
        self.assertEqual(codigo, 0, error)
        self.assertEqual(salida, "INC-2026-001\n")
        self.assertEqual(reloj.dormidas, [2.0])
        self.assertEqual(len(gets(sim)), 2)

    def test_espera_pagina_el_eventlog_del_equipo(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        sim.filas.append({
            "event_id": 6000, "device_id": 11, "host": 11,
            "hostname": "router-1", "sysName": "router-1",
            "datetime": "2026-12-03 07:00:00",
            "message": "[APERTURA #claveVieja1] texto",
            "type": "incidencia", "reference": "INC-2026-050",
            "username": "operador", "severity": 4,
        })
        for i in range(5):
            sim.filas.append({
                "event_id": 6001 + i, "device_id": 11, "host": 11,
                "hostname": "router-1", "sysName": "router-1",
                "datetime": "2026-12-03 08:0%d:00" % i,
                "message": "[NOTA #ruido000%d] ruido" % i,
                "type": "incidencia", "reference": "INC-2026-051",
                "username": "operador", "severity": 2,
            })
        reloj = RelojFalso()
        anterior = cliente.LIMITE_SONDEO
        cliente.LIMITE_SONDEO = 2
        try:
            encontrado = cliente.esperar_codigo(
                cliente.ClienteHTTP(cliente.Configuracion(sim.url, TOKEN_SIMULADO)),
                ["router-1"], "claveVieja1", 5,
                reloj=reloj.reloj, dormir=reloj.dormir,
            )
        finally:
            cliente.LIMITE_SONDEO = anterior
        self.assertEqual(encontrado, "INC-2026-050")
        self.assertEqual(reloj.dormidas, [])

    def test_espera_revisa_varios_equipos(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        sim.filas.append({
            "event_id": 7000, "device_id": 12, "host": 12,
            "hostname": "router-2", "sysName": "router-2",
            "datetime": "2026-12-03 08:00:00",
            "message": "[APERTURA #claveZ123] texto",
            "type": "incidencia", "reference": "INC-2026-009",
            "username": "operador", "severity": 4,
        })

        class ClienteFalso:
            def __init__(self):
                self.consultas = []

            def eventlog(self, host=None, limite=200, inicio=0, sortorder="DESC"):
                self.consultas.append(host)
                if host == "router-2":
                    return sim.filas, len(sim.filas)
                return [], 0

        falso = ClienteFalso()
        codigo = cliente.esperar_codigo(
            falso, ["router-1", "router-2"], "claveZ123", 5,
            reloj=RelojFalso().reloj, dormir=RelojFalso().dormir,
        )
        self.assertEqual(codigo, "INC-2026-009")
        self.assertEqual(falso.consultas, ["router-1", "router-2"])

    def test_fallos_parciales_y_reintento_con_clave(self):
        sim = LibreNMSFalso(retraso_ingesta=0, fallar_post={"router-2": (500, "fallo interno")})
        self.addCleanup(sim.cerrar)
        codigo, salida, error = correr(
            ["abrir", "-e", "router-1", "-e", "router-2", "--clave", "abcdef123456",
             "--espera", "0", "texto"], sim
        )
        self.assertEqual(codigo, 4)
        self.assertEqual(error, "")
        self.assertIn("Parcial: entraron 1 de 2 equipos.", salida)
        self.assertIn("Entraron: router-1", salida)
        self.assertIn("No entraron: router-2 (HTTP 500: fallo interno)", salida)
        self.assertIn("clave: abcdef123456", salida)
        self.assertIn("bitacora estado abcdef123456", salida)
        self.assertIn("--clave abcdef123456", salida)
        self.assertEqual(len(posts(sim)), 2)

        sim.fallar_post.clear()
        reloj = RelojFalso()
        codigo, salida2, error2 = correr(
            ["abrir", "-e", "router-2", "--clave", "abcdef123456", "--espera", "10", "texto"],
            sim, reloj=reloj.reloj, dormir=reloj.dormir,
        )
        self.assertEqual(codigo, 0, error2)
        self.assertEqual(salida2.strip(), "INC-2026-001")
        self.assertEqual(reloj.dormidas, [])
        self.assertEqual({f["reference"] for f in sim.filas}, {"INC-2026-001"})
        self.assertEqual(len(posts(sim)), 3)
        self.assertTrue(all(clave_de_texto(p["cuerpo"]["text"]) == "abcdef123456"
                            for p in posts(sim)))

    def test_parcial_con_codigo_asignado(self):
        sim = LibreNMSFalso(retraso_ingesta=0, fallar_post={"router-2": (503, "no disponible")})
        self.addCleanup(sim.cerrar)
        reloj = RelojFalso()
        codigo, salida, error = correr(
            ["abrir", "-e", "router-1", "-e", "router-2", "--clave", "abcdef123456",
             "--espera", "10", "texto"], sim, reloj=reloj.reloj, dormir=reloj.dormir,
        )
        self.assertEqual(codigo, 4)
        self.assertIn("Código: INC-2026-001", salida)
        self.assertIn("No entraron: router-2 (HTTP 503: no disponible)", salida)
        self.assertIn("--clave abcdef123456", salida)
        self.assertNotIn("clave: abcdef123456", salida)
        self.assertEqual(reloj.dormidas, [])
        self.assertEqual(len(posts(sim)), 2)

    def test_todos_los_post_fallan(self):
        sim = LibreNMSFalso(
            retraso_ingesta=0,
            fallar_post={"router-1": (500, "error uno"), "router-2": (403, "prohibido")},
        )
        self.addCleanup(sim.cerrar)
        codigo, salida, error = correr(
            ["abrir", "-e", "router-1", "-e", "router-2", "--clave", "abcdef123456",
             "--espera", "9", "texto"], sim
        )
        self.assertEqual(codigo, 1)
        self.assertEqual(salida, "")
        self.assertEqual(len(error.strip().splitlines()), 1)
        self.assertIn("router-1 (HTTP 500: error uno)", error)
        self.assertIn("router-2 (HTTP 403: prohibido)", error)
        self.assertIn("--clave abcdef123456", error)
        self.assertEqual(len(posts(sim)), 2)
        self.assertEqual(len(gets(sim)), 0)
        self.assertEqual(sim.filas, [])

    def test_equipo_inexistente_y_no_autorizado(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        codigo, salida, error = correr(
            ["abrir", "-e", "router-99", "--espera", "0", "texto"], sim
        )
        self.assertEqual(codigo, 1)
        self.assertEqual(salida, "")
        self.assertIn("HTTP 404", error)
        self.assertIn("router-99", error)
        self.assertEqual(len(error.strip().splitlines()), 1)

        sim2 = LibreNMSFalso(retraso_ingesta=0, token_esperado="otro-token")
        self.addCleanup(sim2.cerrar)
        codigo, salida, error = correr(
            ["abrir", "-e", "router-1", "--espera", "0", "texto"], sim2
        )
        self.assertEqual(codigo, 1)
        self.assertIn("HTTP 401", error)
        self.assertNotIn(TOKEN_SIMULADO, salida + error)
        self.assertEqual(len(error.strip().splitlines()), 1)


class PruebaEstado(unittest.TestCase):
    def test_estado_espera_ingesta_y_luego_codigo(self):
        sim = LibreNMSFalso(retraso_ingesta=2)
        self.addCleanup(sim.cerrar)
        codigo, salida, error = correr(
            ["abrir", "-e", "router-1", "--espera", "0", "texto"], sim
        )
        self.assertEqual(codigo, 3, error)
        clave = clave_de_salida(salida)

        codigo, salida1, error1 = correr(["estado", clave], sim)
        self.assertEqual(codigo, 3)
        self.assertEqual(error1, "")
        self.assertIn("todavía no tiene código asignado", salida1)
        self.assertIn(clave, salida1)

        codigo, salida2, error2 = correr(["estado", clave], sim)
        self.assertEqual(codigo, 0, error2)
        self.assertEqual(salida2.strip(), "INC-2026-001")

    def test_estado_clave_sin_apertura(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        codigo, salida, error = correr(["estado", "claveInexistente"], sim)
        self.assertEqual(codigo, 3)
        self.assertEqual(error, "")
        self.assertIn("todavía no tiene código asignado", salida)

    def test_estado_clave_invalida(self):
        sim = LibreNMSFalso()
        self.addCleanup(sim.cerrar)
        codigo, salida, error = correr(["estado", "abc"], sim)
        self.assertEqual(codigo, 2)
        self.assertEqual(salida, "")
        self.assertEqual(len(error.strip().splitlines()), 1)
        self.assertEqual(sim.servidor.peticiones, [])

    def test_estado_busca_en_varios_equipos(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        for device_id, nombre in ((12, "router-2"), (13, "router-3")):
            sim.filas.append({
                "event_id": 8000 + device_id, "device_id": device_id, "host": device_id,
                "hostname": nombre, "sysName": nombre,
                "datetime": "2026-12-03 08:00:00",
                "message": "[APERTURA #claveGlobal1] texto",
                "type": "incidencia", "reference": "INC-2026-007",
                "username": "operador", "severity": 4,
            })
        codigo, salida, error = correr(["estado", "claveGlobal1"], sim)
        self.assertEqual(codigo, 0, error)
        self.assertEqual(salida.strip(), "INC-2026-007")


if __name__ == "__main__":
    unittest.main()
