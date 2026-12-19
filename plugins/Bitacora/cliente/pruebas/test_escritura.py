# SPDX-License-Identifier: GPL-3.0-or-later
# Copyright (c) 2026 Alma Creativa
import io
import json
import re
import unittest

import ayuda
from simulador import LibreNMSFalso, TOKEN_SIMULADO

cliente = ayuda.cargar_cliente()

CODIGO = "INC-2026-010"


def correr(argv, sim, entrada="", reloj=None, dormir=None):
    entorno = {
        "HOME": "/nonexistent",
        "BITACORA_URL": sim.url,
        "BITACORA_TOKEN": TOKEN_SIMULADO,
    }
    salida, error = io.StringIO(), io.StringIO()
    codigo = cliente.main(
        argv, entorno=entorno, entrada=io.StringIO(entrada),
        salida=salida, error=error, reloj=reloj, dormir=dormir,
    )
    return codigo, salida.getvalue(), error.getvalue()


def agregar_incidente(sim, codigo=CODIGO, equipos=None, mensaje=None):
    equipos = equipos or [("router-1", 11), ("router-2", 12)]
    mensaje = mensaje or "[APERTURA #claveOpen1] enlace caído"
    base = 9000 + len(sim.filas) * 10
    for indice, (nombre, device_id) in enumerate(equipos, 1):
        sim.filas.append({
            "event_id": base + indice,
            "device_id": device_id,
            "host": device_id,
            "hostname": nombre,
            "sysName": nombre,
            "datetime": "2026-12-03 08:00:00",
            "message": mensaje,
            "type": "incidencia",
            "reference": codigo,
            "username": "operador",
            "severity": 4,
        })


def posts(sim):
    return [p for p in sim.servidor.peticiones if p["metodo"] == "POST"]


def gets(sim):
    return [p for p in sim.servidor.peticiones if p["metodo"] == "GET"]


def clave_de_texto(texto):
    m = re.search(r"#([A-Za-z0-9_-]{6,40})", texto)
    return m.group(1) if m else None


class PruebaNota(unittest.TestCase):
    def test_nota_sin_e_usa_equipos_del_eventlog(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        agregar_incidente(sim)
        codigo, salida, error = correr(["nota", CODIGO, "revisando <5 ms"], sim)
        self.assertEqual(codigo, 0, error)
        self.assertEqual(error, "")
        self.assertIn("Nota enviada a INC-2026-010", salida)
        self.assertIn("router-1", salida)
        self.assertIn("router-2", salida)
        envios = posts(sim)
        self.assertEqual(len(envios), 2)
        self.assertEqual([p["ruta"] for p in envios], [
            "/api/v0/devices/router-1/eventlog",
            "/api/v0/devices/router-2/eventlog",
        ])
        claves = set()
        for envio in envios:
            cuerpo = envio["cuerpo"]
            self.assertEqual(cuerpo["type"], "incidencia")
            self.assertEqual(cuerpo["severity"], 2)
            self.assertEqual(cuerpo["reference"], CODIGO)
            self.assertRegex(cuerpo["text"], r"^\[NOTA #[A-Za-z0-9_-]{6,40}\] revisando <5 ms$")
            claves.add(clave_de_texto(cuerpo["text"]))
            self.assertEqual(envio["cabeceras"]["x-auth-token"], TOKEN_SIMULADO)
        self.assertEqual(len(claves), 1)
        self.assertNotIn(TOKEN_SIMULADO, salida + error)
        self.assertEqual(len([f for f in sim.filas if f["message"].startswith("[NOTA")]), 2)

    def test_nota_con_e_no_consulta_eventlog(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        codigo, salida, error = correr(
            ["nota", "INC-2026-099", "-e", "router-3", "-e", "router-3", "-"], sim,
            entrada="texto por\nstdin <5 ms\n",
        )
        self.assertEqual(codigo, 0, error)
        self.assertEqual(error, "")
        self.assertEqual(len(gets(sim)), 0)
        envios = posts(sim)
        self.assertEqual(len(envios), 1)
        self.assertEqual(envios[0]["ruta"], "/api/v0/devices/router-3/eventlog")
        self.assertEqual(envios[0]["cuerpo"]["reference"], "INC-2026-099")
        self.assertTrue(envios[0]["cuerpo"]["text"].endswith("] texto por\nstdin <5 ms"))

    def test_nota_con_e_explicito_no_busca_en_eventlog(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        codigo, _, error = correr(
            ["nota", CODIGO, "-e", "router-1", "-e", "router-2", "--clave", "claveNota1", "hola"],
            sim,
        )
        self.assertEqual(codigo, 0, error)
        envios = posts(sim)
        self.assertEqual(len(envios), 2)
        self.assertEqual({clave_de_texto(p["cuerpo"]["text"]) for p in envios}, {"claveNota1"})
        self.assertEqual(len(gets(sim)), 0)

    def test_nota_sin_equipos_pide_e(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        codigo, salida, error = correr(["nota", CODIGO, "texto"], sim)
        self.assertEqual(codigo, 1)
        self.assertEqual(salida, "")
        self.assertEqual(len(error.strip().splitlines()), 1)
        self.assertIn(CODIGO, error)
        self.assertIn("-e", error)
        self.assertEqual(posts(sim), [])
        self.assertEqual(len(gets(sim)), 1)

    def test_nota_con_e_para_codigo_purgado(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        codigo, _, error = correr(
            ["nota", CODIGO, "-e", "router-1", "--clave", "clavePurg1", "nota"], sim
        )
        self.assertEqual(codigo, 0, error)
        self.assertEqual(len(posts(sim)), 1)

    def test_nota_codigo_invalido_y_texto_invalido_no_envian(self):
        sim = LibreNMSFalso()
        self.addCleanup(sim.cerrar)
        casos = [
            (["nota", "INC-26-010", "-e", "router-1", "texto"], 2),
            (["nota", CODIGO, "-e", "router-1", ""], 2),
            (["nota", CODIGO, "-e", "router-1", "   \n"], 2),
            (["nota", CODIGO, "-e", "router-1", "x" * 501], 2),
            (["nota", CODIGO, "-e", "router-1", "--clave", "abc", "texto"], 2),
            (["nota", CODIGO, "-e", "router-1", "-"], 2),
        ]
        for argv, esperado in casos:
            codigo, salida, error = correr(argv, sim)
            self.assertEqual(codigo, esperado, (argv, error))
            self.assertEqual(salida, "")
            self.assertEqual(len(error.strip().splitlines()), 1, argv)
        self.assertEqual(sim.servidor.peticiones, [])

    def test_nota_texto_de_500_caracteres_se_acepta(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        texto = "y" * 500
        codigo, _, error = correr(["nota", CODIGO, "-e", "router-1", texto], sim)
        self.assertEqual(codigo, 0, error)
        self.assertTrue(posts(sim)[0]["cuerpo"]["text"].endswith("] " + texto))

    def test_nota_parcial_y_reintento(self):
        sim = LibreNMSFalso(retraso_ingesta=0, fallar_post={"router-2": (500, "fallo dos")})
        self.addCleanup(sim.cerrar)
        agregar_incidente(sim)
        codigo, salida, error = correr(
            ["nota", CODIGO, "--clave", "abcdef123456", "revisando"], sim
        )
        self.assertEqual(codigo, 4)
        self.assertEqual(error, "")
        self.assertIn("Parcial: entraron 1 de 2 equipos.", salida)
        self.assertIn("Entraron: router-1", salida)
        self.assertIn("No entraron: router-2 (HTTP 500: fallo dos)", salida)
        self.assertIn("Incidente: INC-2026-010", salida)
        self.assertIn("--clave abcdef123456", salida)
        self.assertEqual(len(posts(sim)), 2)
        claves = {clave_de_texto(p["cuerpo"]["text"]) for p in posts(sim)}
        self.assertEqual(claves, {"abcdef123456"})

        sim.fallar_post.clear()
        codigo, salida2, error2 = correr(
            ["nota", CODIGO, "-e", "router-2", "--clave", "abcdef123456", "revisando"], sim
        )
        self.assertEqual(codigo, 0, error2)
        self.assertIn("Nota enviada a INC-2026-010", salida2)
        self.assertEqual(len(posts(sim)), 3)
        self.assertEqual(clave_de_texto(posts(sim)[2]["cuerpo"]["text"]), "abcdef123456")

    def test_nota_todos_los_post_fallan(self):
        sim = LibreNMSFalso(
            retraso_ingesta=0,
            fallar_post={"router-1": (500, "uno"), "router-2": (503, "dos")},
        )
        self.addCleanup(sim.cerrar)
        agregar_incidente(sim)
        codigo, salida, error = correr(
            ["nota", CODIGO, "--clave", "abcdef123456", "revisando"], sim
        )
        self.assertEqual(codigo, 1)
        self.assertEqual(salida, "")
        self.assertEqual(len(error.strip().splitlines()), 1)
        self.assertIn("No entró ningún equipo para INC-2026-010", error)
        self.assertIn("router-1 (HTTP 500: uno)", error)
        self.assertIn("router-2 (HTTP 503: dos)", error)
        self.assertIn("--clave abcdef123456", error)
        self.assertEqual(len(posts(sim)), 2)

    def test_nota_no_autorizada_sin_fuga_de_token(self):
        sim = LibreNMSFalso(retraso_ingesta=0, token_esperado="otro")
        self.addCleanup(sim.cerrar)
        codigo, salida, error = correr(
            ["nota", CODIGO, "-e", "router-1", "texto"], sim
        )
        self.assertEqual(codigo, 1)
        self.assertIn("HTTP 401", error)
        self.assertNotIn(TOKEN_SIMULADO, salida + error)
        self.assertEqual(len(error.strip().splitlines()), 1)


class PruebaCerrar(unittest.TestCase):
    def test_cerrar_por_clave_y_por_etiqueta(self):
        for causa, etiqueta in (("energia", "Energía"), ("Configuración", "Configuración"),
                                ("fibra", "Fibra / enlace")):
            sim = LibreNMSFalso(retraso_ingesta=0)
            self.addCleanup(sim.cerrar)
            codigo, salida, error = correr(
                ["cerrar", CODIGO, "--causa", causa, "-e", "router-1", "resuelto"],
                sim,
            )
            self.assertEqual(codigo, 0, (causa, error))
            self.assertEqual(error, "")
            self.assertIn("Cierre enviado a INC-2026-010 (causa: %s)" % etiqueta, salida)
            envios = posts(sim)
            self.assertEqual(len(envios), 1)
            cuerpo = envios[0]["cuerpo"]
            self.assertEqual(cuerpo["type"], "incidencia")
            self.assertEqual(cuerpo["severity"], 1)
            self.assertEqual(cuerpo["reference"], CODIGO)
            self.assertRegex(
                cuerpo["text"],
                r"^\[CIERRE · causa: %s #[A-Za-z0-9_-]{6,40}\] resuelto$" % re.escape(etiqueta),
            )

    def test_cerrar_sin_e_usa_equipos_del_eventlog(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        agregar_incidente(sim)
        codigo, salida, error = correr(
            ["cerrar", CODIGO, "--causa", "hardware", "cambiado"], sim
        )
        self.assertEqual(codigo, 0, error)
        envios = posts(sim)
        self.assertEqual(len(envios), 2)
        self.assertEqual([p["ruta"] for p in envios], [
            "/api/v0/devices/router-1/eventlog",
            "/api/v0/devices/router-2/eventlog",
        ])
        self.assertEqual({p["cuerpo"]["reference"] for p in envios}, {CODIGO})
        for envio in envios:
            self.assertRegex(
                envio["cuerpo"]["text"],
                r"^\[CIERRE · causa: Hardware #[A-Za-z0-9_-]{6,40}\] cambiado$",
            )
        claves = {clave_de_texto(p["cuerpo"]["text"]) for p in envios}
        self.assertEqual(len(claves), 1)

    def test_cerrar_validaciones(self):
        sim = LibreNMSFalso()
        self.addCleanup(sim.cerrar)
        casos = [
            (["cerrar", CODIGO, "--causa", "inventada", "-e", "router-1", "texto"], 2),
            (["cerrar", "MALO", "--causa", "energia", "-e", "router-1", "texto"], 2),
            (["cerrar", CODIGO, "--causa", "energia", "-e", "router-1", ""], 2),
            (["cerrar", CODIGO, "--causa", "energia", "-e", "router-1", "x" * 501], 2),
            (["cerrar", CODIGO, "--causa", "energia", "-e", "router-1", "--clave", "xx", "texto"], 2),
        ]
        for argv, esperado in casos:
            codigo, salida, error = correr(argv, sim)
            self.assertEqual(codigo, esperado, (argv, error))
            self.assertEqual(salida, "")
            self.assertEqual(len(error.strip().splitlines()), 1, argv)
        self.assertEqual(sim.servidor.peticiones, [])
        r = ayuda.ejecutar_cliente(
            ["cerrar", CODIGO, "-e", "router-1", "texto"],
            entorno=ayuda.entorno_limpio(home="/nonexistent"),
        )
        self.assertEqual(r.returncode, 2)
        self.assertEqual(len(r.stderr.strip().splitlines()), 1)
        self.assertIn("--causa", r.stderr)

    def test_cerrar_sin_equipos_pide_e(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        codigo, salida, error = correr(["cerrar", CODIGO, "--causa", "otro", "texto"], sim)
        self.assertEqual(codigo, 1)
        self.assertEqual(salida, "")
        self.assertEqual(len(error.strip().splitlines()), 1)
        self.assertIn(CODIGO, error)
        self.assertIn("-e", error)
        self.assertEqual(posts(sim), [])

    def test_cerrar_parcial(self):
        sim = LibreNMSFalso(retraso_ingesta=0, fallar_post={"router-2": (500, "fallo dos")})
        self.addCleanup(sim.cerrar)
        agregar_incidente(sim)
        codigo, salida, error = correr(
            ["cerrar", CODIGO, "--causa", "proveedor", "--clave", "abcdef123456", "listo"],
            sim,
        )
        self.assertEqual(codigo, 4)
        self.assertEqual(error, "")
        self.assertIn("Parcial: entraron 1 de 2 equipos.", salida)
        self.assertIn("Entraron: router-1", salida)
        self.assertIn("No entraron: router-2 (HTTP 500: fallo dos)", salida)
        self.assertIn("Incidente: INC-2026-010", salida)
        self.assertIn("--clave abcdef123456", salida)
        envios = posts(sim)
        self.assertEqual(len(envios), 2)
        for envio in envios:
            self.assertRegex(
                envio["cuerpo"]["text"],
                r"^\[CIERRE · causa: Proveedor upstream #abcdef123456\] listo$",
            )

    def test_cerrar_todos_los_post_fallan(self):
        sim = LibreNMSFalso(
            retraso_ingesta=0,
            fallar_post={"router-1": (500, "uno"), "router-2": (500, "dos")},
        )
        self.addCleanup(sim.cerrar)
        agregar_incidente(sim)
        codigo, salida, error = correr(
            ["cerrar", CODIGO, "--causa", "otro", "--clave", "abcdef123456", "listo"], sim
        )
        self.assertEqual(codigo, 1)
        self.assertEqual(salida, "")
        self.assertEqual(len(error.strip().splitlines()), 1)
        self.assertIn("--clave abcdef123456", error)
        self.assertEqual(len(posts(sim)), 2)


class PruebaPaginacionEnEscritura(unittest.TestCase):
    def test_nota_sin_e_encuentra_equipos_en_paginas(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        agregar_incidente(sim, equipos=[("router-1", 11), ("router-2", 12)])
        for i in range(4):
            sim.filas.append({
                "event_id": 100 + i, "device_id": 21, "host": 21,
                "hostname": "switch-1", "sysName": "switch-1",
                "datetime": "2026-12-03 09:00:0%d" % i,
                "message": "[NOTA #otraNota%d] ruido" % i,
                "type": "incidencia", "reference": "INC-2026-020",
                "username": "operador", "severity": 2,
            })
        entorno = {
            "HOME": "/nonexistent",
            "BITACORA_URL": sim.url,
            "BITACORA_TOKEN": TOKEN_SIMULADO,
        }
        salida, error = io.StringIO(), io.StringIO()
        anterior = cliente.LIMITE_EVENTLOG
        cliente.LIMITE_EVENTLOG = 2
        try:
            codigo = cliente.main(
                ["nota", CODIGO, "texto"], entorno=entorno,
                entrada=io.StringIO(""), salida=salida, error=error,
            )
        finally:
            cliente.LIMITE_EVENTLOG = anterior
        self.assertEqual(codigo, 0, error.getvalue())
        rutas = sorted(p["ruta"] for p in posts(sim))
        self.assertEqual(rutas, [
            "/api/v0/devices/router-1/eventlog",
            "/api/v0/devices/router-2/eventlog",
        ])



class PruebaFlujoCompleto(unittest.TestCase):
    def test_abrir_nota_cerrar_listar_y_ver(self):
        sim = LibreNMSFalso(retraso_ingesta=0)
        self.addCleanup(sim.cerrar)
        codigo, salida, error = correr(
            ["abrir", "-e", "router-1", "-e", "router-2", "--clave", "claveFlujo1",
             "enlace <5 ms"], sim
        )
        self.assertEqual(codigo, 0, error)
        self.assertEqual(salida.strip(), "INC-2026-001")

        codigo, salida, error = correr(["nota", "INC-2026-001", "revisando"], sim)
        self.assertEqual(codigo, 0, error)
        self.assertIn("Nota enviada a INC-2026-001", salida)

        codigo, salida, error = correr(
            ["cerrar", "INC-2026-001", "--causa", "energia", "resuelto"], sim
        )
        self.assertEqual(codigo, 0, error)
        self.assertIn("causa: Energía", salida)

        codigo, salida, error = correr(["listar", "--todos", "--json"], sim)
        self.assertEqual(codigo, 0, error)
        datos = json.loads(salida)
        self.assertEqual(len(datos), 1)
        incidente = datos[0]
        self.assertEqual(incidente["codigo"], "INC-2026-001")
        self.assertEqual(incidente["estado"], "cerrado")
        self.assertEqual(incidente["titulo"], "enlace <5 ms")
        self.assertEqual(incidente["causa"], "Energía")
        self.assertEqual(incidente["n_entradas"], 3)
        self.assertEqual(len(incidente["equipos"]), 2)
        self.assertIsNotNone(incidente["segundos"])

        codigo, salida, error = correr(["ver", "INC-2026-001"], sim)
        self.assertEqual(codigo, 0, error)
        self.assertIn("INC-2026-001 — cerrado", salida)
        self.assertIn("Causa: Energía", salida)
        self.assertIn("APERTURA", salida)
        self.assertIn("NOTA", salida)
        self.assertIn("CIERRE", salida)
        self.assertIn("revisando", salida)
        self.assertIn("resuelto", salida)


if __name__ == "__main__":
    unittest.main()
