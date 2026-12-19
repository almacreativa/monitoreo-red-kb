# SPDX-License-Identifier: GPL-3.0-or-later
# Copyright (c) 2026 Alma Creativa
import io
import json
import os
import tempfile
import unittest

import ayuda

cliente = ayuda.cargar_cliente()
ServidorFalso = ayuda.ServidorFalso

TOKEN_PRUEBA = "TOKENSECRETO_0123456789"


def fila(event_id, codigo, fecha, mensaje, tipo="incidencia", device_id=1,
         hostname="router-1", username="operador"):
    return {
        "event_id": event_id,
        "device_id": device_id,
        "host": device_id,
        "hostname": hostname,
        "sysName": hostname,
        "datetime": fecha,
        "message": mensaje,
        "type": tipo,
        "reference": codigo,
        "username": username,
        "severity": 2,
    }


class PruebaInterpretarMensaje(unittest.TestCase):
    def test_formatos(self):
        self.assertEqual(
            cliente.interpretar_mensaje("[APERTURA #abc123] corte <5 ms"),
            {"accion": "apertura", "causa": None, "texto": "corte <5 ms", "clave": "abc123"},
        )
        self.assertEqual(
            cliente.interpretar_mensaje("[NOTA #abc123] hola"),
            {"accion": "nota", "causa": None, "texto": "hola", "clave": "abc123"},
        )
        self.assertEqual(
            cliente.interpretar_mensaje("[CIERRE · causa: Energía #abc123] listo"),
            {"accion": "cierre", "causa": "Energía", "texto": "listo", "clave": "abc123"},
        )
        self.assertEqual(
            cliente.interpretar_mensaje("[cierre · causa: energia #abc123] listo")["causa"],
            "Energía",
        )
        self.assertEqual(
            cliente.interpretar_mensaje("[CIERRE · causa: Fibra / enlace] listo")["causa"],
            "Fibra / enlace",
        )
        self.assertEqual(
            cliente.interpretar_mensaje("[CIERRE · causa: inexistente] listo")["causa"],
            "Sin clasificar",
        )
        self.assertEqual(
            cliente.interpretar_mensaje("[CIERRE] listo")["causa"],
            "Sin clasificar",
        )
        self.assertEqual(
            cliente.interpretar_mensaje("[apertura] sin clave")["accion"],
            "apertura",
        )

    def test_texto_sin_corchetes_es_nota(self):
        self.assertEqual(
            cliente.interpretar_mensaje("latencia <5 ms"),
            {"accion": "nota", "causa": None, "texto": "latencia <5 ms", "clave": None},
        )

    def test_invalidos(self):
        self.assertIsNone(cliente.interpretar_mensaje("[FOO #abc123] x"))
        self.assertIsNone(cliente.interpretar_mensaje("[NOTA #abc123] "))
        self.assertIsNone(cliente.interpretar_mensaje("[NOTA #abc123"))
        self.assertIsNone(cliente.interpretar_mensaje(""))
        self.assertIsNone(cliente.interpretar_mensaje(None))

    def test_texto_multilinea_y_caracteres(self):
        r = cliente.interpretar_mensaje("[NOTA #abc123] línea 1\nlínea 2 <b>")
        self.assertEqual(r["texto"], "línea 1\nlínea 2 <b>")


class PruebaDerivacion(unittest.TestCase):
    def _derivar(self, filas):
        return cliente.incidentes_desde_filas(filas)

    def test_abierto_con_dos_equipos(self):
        filas = [
            fila(10, "INC-2026-001", "2026-12-03 08:19:06",
                 "[APERTURA #clave1] enlace caído", device_id=1, hostname="router-1"),
            fila(11, "INC-2026-001", "2026-12-03 08:19:06",
                 "[APERTURA #clave1] enlace caído", device_id=2, hostname="router-2"),
        ]
        incidente = self._derivar(filas)["INC-2026-001"]
        self.assertEqual(incidente["estado"], "abierto")
        self.assertEqual(incidente["abierto"], "2026-12-03 08:19:06")
        self.assertIsNone(incidente["cerrado"])
        self.assertIsNone(incidente["causa"])
        self.assertIsNone(incidente["segundos"])
        self.assertEqual(incidente["intervalos"], [["2026-12-03 08:19:06", None]])
        self.assertEqual(incidente["titulo"], "enlace caído")
        self.assertEqual(incidente["n_entradas"], 1)
        self.assertEqual(incidente["equipos"], [
            {"id": 1, "nombre": "router-1"}, {"id": 2, "nombre": "router-2"},
        ])
        entrada = incidente["entradas"][0]
        self.assertEqual(len(entrada["equipos"]), 2)
        self.assertEqual(entrada["eventos"], [10, 11])
        self.assertEqual(entrada["clave"], "clave1")

    def test_cerrado_con_nota_y_cierre(self):
        filas = [
            fila(1, "INC-2026-002", "2026-12-03 08:00:00", "[APERTURA #aaaaaaaa] falla"),
            fila(2, "INC-2026-002", "2026-12-03 08:10:00", "[NOTA #bbbbbbbb] revisando"),
            fila(3, "INC-2026-002", "2026-12-03 08:30:00",
                 "[CIERRE · causa: Hardware #cccccccc] resuelto"),
        ]
        incidente = self._derivar(filas)["INC-2026-002"]
        self.assertEqual(incidente["estado"], "cerrado")
        self.assertEqual(incidente["cerrado"], "2026-12-03 08:30:00")
        self.assertEqual(incidente["causa"], "Hardware")
        self.assertEqual(incidente["segundos"], 1800)
        self.assertEqual(incidente["intervalos"], [["2026-12-03 08:00:00", "2026-12-03 08:30:00"]])
        self.assertEqual(incidente["n_entradas"], 3)
        self.assertEqual([e["accion"] for e in incidente["entradas"]], ["apertura", "nota", "cierre"])

    def test_nota_post_mortem_no_reabre(self):
        filas = [
            fila(1, "INC-2026-003", "2026-12-03 08:00:00", "[APERTURA #aaaaaaaa] falla"),
            fila(2, "INC-2026-003", "2026-12-03 08:30:00", "[CIERRE · causa: Otro #bbbbbbbb] ok"),
            fila(3, "INC-2026-003", "2026-12-03 09:00:00", "[NOTA #cccccccc] post mortem"),
        ]
        incidente = self._derivar(filas)["INC-2026-003"]
        self.assertEqual(incidente["estado"], "cerrado")
        self.assertEqual(incidente["cerrado"], "2026-12-03 08:30:00")
        self.assertEqual(incidente["causa"], "Otro")

    def test_reapertura_dos_intervalos_y_abierto(self):
        filas = [
            fila(1, "INC-2026-004", "2026-12-03 08:00:00", "[APERTURA #aaaaaaaa] falla"),
            fila(2, "INC-2026-004", "2026-12-03 09:00:00", "[CIERRE · causa: Radio #bbbbbbbb] ok"),
            fila(3, "INC-2026-004", "2026-12-03 10:00:00", "[APERTURA #cccccccc] volvió"),
            fila(4, "INC-2026-004", "2026-12-03 10:30:00", "[CIERRE · causa: Proveedor #dddddddd] ok2"),
            fila(5, "INC-2026-004", "2026-12-03 11:00:00", "[APERTURA #eeeeeeee] otra vez"),
        ]
        incidente = self._derivar(filas)["INC-2026-004"]
        self.assertEqual(incidente["estado"], "abierto")
        self.assertIsNone(incidente["segundos"])
        self.assertEqual(incidente["intervalos"], [
            ["2026-12-03 08:00:00", "2026-12-03 09:00:00"],
            ["2026-12-03 10:00:00", "2026-12-03 10:30:00"],
            ["2026-12-03 11:00:00", None],
        ])
        self.assertEqual(incidente["causa"], "Proveedor upstream")
        self.assertEqual(incidente["titulo"], "falla")

    def test_apertura_repetida_y_cierre_repetido(self):
        filas = [
            fila(1, "INC-2026-005", "2026-12-03 08:00:00", "[APERTURA #aaaaaaaa] falla"),
            fila(2, "INC-2026-005", "2026-12-03 08:05:00", "[APERTURA #bbbbbbbb] repetida"),
            fila(3, "INC-2026-005", "2026-12-03 08:30:00", "[CIERRE · causa: Otro #cccccccc] ok"),
            fila(4, "INC-2026-005", "2026-12-03 08:40:00", "[CIERRE · causa: Otro #dddddddd] repetido"),
        ]
        incidente = self._derivar(filas)["INC-2026-005"]
        self.assertEqual(incidente["estado"], "cerrado")
        self.assertEqual(incidente["intervalos"], [["2026-12-03 08:00:00", "2026-12-03 08:30:00"]])
        self.assertEqual(incidente["segundos"], 1800)
        self.assertEqual(incidente["titulo"], "falla")

    def test_empate_de_fecha_ordena_apertura_nota_cierre(self):
        filas = [
            fila(9, "INC-2026-006", "2026-12-03 08:00:00", "[CIERRE · causa: Hardware] ok"),
            fila(8, "INC-2026-006", "2026-12-03 08:00:00", "[NOTA] nota"),
            fila(7, "INC-2026-006", "2026-12-03 08:00:00", "[APERTURA] arranque"),
        ]
        incidente = self._derivar(filas)["INC-2026-006"]
        self.assertEqual([e["accion"] for e in incidente["entradas"]],
                         ["apertura", "nota", "cierre"])
        self.assertEqual(incidente["estado"], "cerrado")
        self.assertEqual(incidente["causa"], "Hardware")

    def test_ignora_filas_ajenas_y_mal_formadas(self):
        filas = [
            fila(1, "INC-2026-007", "2026-12-03 08:00:00", "[APERTURA #aaaaaaaa] válida"),
            fila(2, "INC-2026-007", "2026-12-03 08:01:00", "[APERTURA #bbbbbbbb] otra", tipo="sensores"),
            fila(3, "NO-CODE", "2026-12-03 08:02:00", "[APERTURA #cccccccc] código malo"),
            fila(4, "INC-2026-007", "2026-12-03 08:03:00", "[FOO #dddddddd] acción mala"),
            "no es un dict",
        ]
        incidentes = self._derivar(filas)
        self.assertEqual(list(incidentes.keys()), ["INC-2026-007"])
        self.assertEqual(incidentes["INC-2026-007"]["n_entradas"], 1)

    def test_ultimo_nombre_del_equipo(self):
        filas = [
            fila(1, "INC-2026-008", "2026-12-03 08:00:00", "[APERTURA #aaaaaaaa] falla",
                 device_id=7, hostname="viejo-nombre"),
            fila(2, "INC-2026-008", "2026-12-03 08:10:00", "[NOTA #bbbbbbbb] nota",
                 device_id=7, hostname="nuevo-nombre"),
        ]
        incidente = self._derivar(filas)["INC-2026-008"]
        self.assertEqual(incidente["equipos"], [{"id": 7, "nombre": "nuevo-nombre"}])
        self.assertEqual(incidente["entradas"][0]["equipos"], [{"id": 7, "nombre": "viejo-nombre"}])
        self.assertEqual(incidente["entradas"][1]["equipos"], [{"id": 7, "nombre": "nuevo-nombre"}])

    def test_sin_clave_agrupa_por_fecha_mensaje_usuario(self):
        filas = [
            fila(1, "INC-2026-009", "2026-12-03 08:00:00", "[APERTURA] falla",
                 device_id=1, hostname="r1", username="ana"),
            fila(2, "INC-2026-009", "2026-12-03 08:00:00", "[APERTURA] falla",
                 device_id=2, hostname="r2", username="ana"),
            fila(3, "INC-2026-009", "2026-12-03 08:00:00", "[APERTURA] falla",
                 device_id=3, hostname="r3", username="luis"),
        ]
        incidente = self._derivar(filas)["INC-2026-009"]
        self.assertEqual(incidente["n_entradas"], 2)
        self.assertEqual(len(incidente["entradas"][0]["equipos"]), 2)
        self.assertEqual(len(incidente["entradas"][1]["equipos"]), 1)

    def test_solo_nota_abierto_sin_intervalos(self):
        filas = [fila(1, "INC-2026-010", "2026-12-03 08:00:00", "[NOTA] algo")]
        incidente = self._derivar(filas)["INC-2026-010"]
        self.assertEqual(incidente["estado"], "abierto")
        self.assertEqual(incidente["abierto"], "2026-12-03 08:00:00")
        self.assertEqual(incidente["intervalos"], [])
        self.assertIsNone(incidente["segundos"])
        self.assertEqual(incidente["titulo"], "algo")

    def test_json_serializable(self):
        filas = [fila(1, "INC-2026-011", "2026-12-03 08:00:00", "[APERTURA #aaaaaaaa] x")]
        incidente = self._derivar(filas)["INC-2026-011"]
        json.dumps(incidente, ensure_ascii=False)


class PruebaPaginacionYListado(unittest.TestCase):
    def setUp(self):
        self.servidor = ServidorFalso()
        self.token = TOKEN_PRUEBA
        self.config = cliente.Configuracion(self.servidor.url, self.token)
        self.api = cliente.ClienteHTTP(self.config)

    def tearDown(self):
        self.servidor.cerrar()

    def test_paginacion_desc_y_sin_duplicados(self):
        filas = [fila(i, "INC-2026-%03d" % i, "2026-12-03 08:0%d:00" % i,
                      "[NOTA] fila %d" % i) for i in range(1, 6)]

        def responder(metodo, ruta, params, cuerpo, cabeceras):
            inicio = int(params.get("start") or 0)
            limite = int(params.get("limit") or 50)
            recorte = list(reversed(filas))[inicio:inicio + limite]
            return 200, {"status": "ok", "logs": recorte, "count": len(recorte), "total": len(filas)}

        self.servidor.responder = responder
        anterior = cliente.LIMITE_EVENTLOG
        cliente.LIMITE_EVENTLOG = 2
        try:
            obtenidas = cliente.obtener_todos_los_logs(self.api)
        finally:
            cliente.LIMITE_EVENTLOG = anterior
        self.assertEqual([f["event_id"] for f in obtenidas], [5, 4, 3, 2, 1])
        starts = [p["params"]["start"] for p in self.servidor.peticiones]
        self.assertEqual(starts, ["0", "2", "4"])

    def test_paginacion_si_el_servidor_devuelve_menos_que_el_limite(self):
        filas = [
            {"event_id": i, "type": "sensores", "reference": None}
            for i in range(1, 4)
        ]

        def responder(metodo, ruta, params, cuerpo, cabeceras):
            inicio = int(params.get("start") or 0)
            recorte = filas[inicio:inicio + 1]
            return 200, {"status": "ok", "logs": recorte, "count": len(recorte), "total": len(filas)}

        self.servidor.responder = responder
        obtenidas = cliente.obtener_todos_los_logs(self.api)
        self.assertEqual([f["event_id"] for f in obtenidas], [1, 2, 3])
        self.assertEqual([p["params"]["start"] for p in self.servidor.peticiones], ["0", "1", "2"])

    def _poblar_eventlog(self):
        filas = [
            fila(101, "INC-2026-001", "2026-12-03 08:00:00",
                 "[APERTURA #aaaaaaaa] enlace caído", device_id=1, hostname="router-1"),
            fila(102, "INC-2026-001", "2026-12-03 08:05:00",
                 "[NOTA #bbbbbbbb] revisando <5 ms", device_id=1, hostname="router-1"),
            fila(103, "INC-2026-002", "2026-12-02 10:00:00",
                 "[APERTURA #cccccccc] disco lleno", device_id=2, hostname="switch-1"),
            fila(104, "INC-2026-002", "2026-12-02 11:00:00",
                 "[CIERRE · causa: Hardware #dddddddd] cambiado", device_id=2, hostname="switch-1"),
            fila(105, "INC-2026-003", "2026-12-01 09:00:00",
                 "[APERTURA #eeeeeeee] antiguo", device_id=3, hostname="router-9"),
            fila(106, "INC-2026-003", "2026-12-01 09:30:00",
                 "[CIERRE · causa: Energía #ffffffff] resuelto", device_id=3, hostname="router-9"),
            fila(107, "INC-2026-999", "2026-12-03 08:10:00", "otra cosa", tipo="sensores"),
        ]
        self.servidor.responder = lambda *a: (200, {
            "status": "ok", "logs": list(reversed(filas)), "count": len(filas), "total": len(filas),
        })

    def _main(self, argv, servidor=None):
        servidor = servidor or self.servidor
        entorno = {
            "HOME": "/nonexistent",
            "BITACORA_URL": servidor.url,
            "BITACORA_TOKEN": self.token,
        }
        salida, error = io.StringIO(), io.StringIO()
        codigo = cliente.main(argv, entorno=entorno, entrada=io.StringIO(""),
                              salida=salida, error=error)
        return codigo, salida.getvalue(), error.getvalue()

    def test_listar_abiertos_por_defecto(self):
        self._poblar_eventlog()
        codigo, salida, error = self._main(["listar"])
        self.assertEqual(codigo, 0)
        self.assertIn("Alcance:", error)
        self.assertEqual(len(error.strip().splitlines()), 1)
        lineas = salida.strip().splitlines()
        self.assertEqual(len(lineas), 1)
        self.assertIn("INC-2026-001", lineas[0])
        self.assertIn("abierto", lineas[0])
        self.assertIn("router-1", lineas[0])
        self.assertIn("enlace caído", lineas[0])
        self.assertNotIn("INC-2026-002", salida)

    def test_listar_todos_y_json(self):
        self._poblar_eventlog()
        codigo, salida, error = self._main(["listar", "--todos", "--json"])
        self.assertEqual(codigo, 0)
        datos = json.loads(salida)
        self.assertEqual([d["codigo"] for d in datos], ["INC-2026-001", "INC-2026-002", "INC-2026-003"])
        self.assertEqual(datos[0]["estado"], "abierto")
        self.assertEqual(datos[1]["estado"], "cerrado")
        self.assertEqual(datos[1]["causa"], "Hardware")
        self.assertEqual(datos[1]["segundos"], 3600)
        self.assertNotIn("entradas", datos[0])
        self.assertEqual(datos[0]["titulo"], "enlace caído")

    def test_listar_todos_humano_incluye_cerrados(self):
        self._poblar_eventlog()
        codigo, salida, _ = self._main(["listar", "--todos"])
        self.assertEqual(codigo, 0)
        self.assertIn("INC-2026-001", salida)
        self.assertIn("INC-2026-002", salida)
        self.assertIn("INC-2026-003", salida)
        self.assertIn("cerrado", salida)
        self.assertIn("causa: Hardware", salida)

    def test_listar_vacio(self):
        self.servidor.responder = lambda *a: (200, {"status": "ok", "logs": [], "total": 0})
        codigo, salida, _ = self._main(["listar"])
        self.assertEqual(codigo, 0)
        self.assertIn("No hay incidentes abiertos", salida)
        codigo, salida, _ = self._main(["listar", "--todos", "--json"])
        self.assertEqual(codigo, 0)
        self.assertEqual(json.loads(salida), [])

    def test_ver_humano_y_json(self):
        self._poblar_eventlog()
        codigo, salida, _ = self._main(["ver", "INC-2026-001"])
        self.assertEqual(codigo, 0)
        self.assertIn("INC-2026-001 — abierto", salida)
        self.assertIn("enlace caído", salida)
        self.assertIn("revisando <5 ms", salida)
        self.assertIn("APERTURA", salida)
        self.assertIn("NOTA", salida)
        self.assertIn("router-1", salida)

        codigo, salida, _ = self._main(["ver", "inc-2026-002", "--json"])
        self.assertEqual(codigo, 0)
        datos = json.loads(salida)
        self.assertEqual(datos["codigo"], "INC-2026-002")
        self.assertEqual(datos["estado"], "cerrado")
        self.assertEqual(datos["causa"], "Hardware")
        self.assertEqual(datos["n_entradas"], 2)
        self.assertEqual([e["accion"] for e in datos["entradas"]], ["apertura", "cierre"])
        self.assertEqual(datos["entradas"][1]["causa"], "Hardware")

    def test_ver_inexistente_y_codigo_invalido(self):
        self._poblar_eventlog()
        codigo, _, error = self._main(["ver", "INC-2026-777"])
        self.assertEqual(codigo, 1)
        self.assertEqual(len(error.strip().splitlines()), 1)
        self.assertIn("INC-2026-777", error)
        self.assertIn("30 días", error)
        codigo, _, error = self._main(["ver", "NO-VALIDO"])
        self.assertEqual(codigo, 2)
        self.assertEqual(len(error.strip().splitlines()), 1)


class PruebaListarVerCLI(unittest.TestCase):
    def setUp(self):
        self.servidor = ServidorFalso()
        filas = [
            fila(1, "INC-2026-001", "2026-12-03 08:00:00",
                 "[APERTURA #aaaaaaaa] enlace <5 ms", device_id=1, hostname="router-1"),
        ]
        self.servidor.responder = lambda *a: (200, {
            "status": "ok", "logs": filas, "count": len(filas), "total": len(filas),
        })
        self.entorno = ayuda.entorno_limpio(extra={
            "BITACORA_URL": self.servidor.url,
            "BITACORA_TOKEN": TOKEN_PRUEBA,
        }, home="/nonexistent")

    def tearDown(self):
        self.servidor.cerrar()

    def test_listar_json_por_subproceso(self):
        r = ayuda.ejecutar_cliente(["listar", "--json"], entorno=self.entorno)
        self.assertEqual(r.returncode, 0, r.stderr)
        datos = json.loads(r.stdout)
        self.assertEqual(datos[0]["codigo"], "INC-2026-001")
        self.assertEqual(datos[0]["titulo"], "enlace <5 ms")
        self.assertNotIn(TOKEN_PRUEBA, r.stdout + r.stderr)

    def test_error_de_red_en_una_linea(self):
        entorno = ayuda.entorno_limpio(extra={
            "BITACORA_URL": "http://127.0.0.1:1",
            "BITACORA_TOKEN": TOKEN_PRUEBA,
        }, home="/nonexistent")
        r = ayuda.ejecutar_cliente(["listar"], entorno=entorno)
        self.assertEqual(r.returncode, 1)
        self.assertEqual(len(r.stderr.strip().splitlines()), 1)
        self.assertNotIn("Traceback", r.stderr)
        self.assertNotIn(TOKEN_PRUEBA, r.stderr + r.stdout)


if __name__ == "__main__":
    unittest.main()
