import sys
import unittest
from datetime import datetime, timezone
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import servicio


class PruebasToken(unittest.TestCase):
    def test_formatos_de_token_validos(self):
        self.assertTrue(servicio.token_valido("12|" + "A" * 20))
        self.assertTrue(servicio.token_valido("1|" + "aB09" * 5))
        self.assertTrue(servicio.token_valido("123456789012345678901234|" + "z" * 40))

    def test_formatos_de_token_invalidos_sin_usar_red(self):
        for token in (
            None,
            "",
            "abc",
            "1|corto",
            "x|" + "A" * 40,
            "12|" + "A" * 19,
            "12|" + "A" * 20 + "-",
            "12|" + "A" * 20 + " ",
            "|" + "A" * 20,
            "12|" + "A" * 19 + "_",
            "١٢|" + "A" * 20,
        ):
            with self.subTest(token=token):
                self.assertFalse(servicio.token_valido(token))

    def test_numero_token_para_auditoria(self):
        self.assertEqual(servicio.numero_token("12|" + "a" * 20), "12")
        self.assertEqual(servicio.numero_token("1|corto"), "1")
        self.assertEqual(servicio.numero_token("abc"), "-")
        self.assertEqual(servicio.numero_token("x|" + "a" * 40), "-")
        self.assertEqual(servicio.numero_token("1" * 21 + "|secreto"), "-")
        self.assertEqual(servicio.numero_token(None), "-")
        self.assertEqual(servicio.numero_token(""), "-")

    def test_linea_de_auditoria_formato(self):
        ahora = datetime(2026, 12, 22, 15, 4, 5, tzinfo=timezone.utc)
        linea = servicio.formatear_auditoria(
            "12|" + "s" * 30, "GET", "/incidentes", 200, ahora
        )
        self.assertEqual(
            linea, "2026-12-22T15:04:05Z token=12 GET /incidentes 200"
        )

    def test_sanitizar_ruta_auditoria(self):
        self.assertEqual(
            servicio.sanitizar_ruta_auditoria("/incidentes/INC-2026-001"),
            "/incidentes/INC-2026-001",
        )
        self.assertEqual(
            servicio.sanitizar_ruta_auditoria("/x?y=1"),
            "/x?y?1",
        )
        self.assertEqual(
            servicio.sanitizar_ruta_auditoria("/a b/ñ%2e%2e"),
            "/a?b/?%2e%2e",
        )
        self.assertEqual(len(servicio.sanitizar_ruta_auditoria("/" + "a" * 300)), 200)


class PruebasRutas(unittest.TestCase):
    def test_rutas_crudas_validas(self):
        for ruta in (
            "/",
            "/salud",
            "/incidentes",
            "/incidentes/INC-2026-001",
            "/equipos/12/incidentes",
            "/_guion-bajo",
        ):
            with self.subTest(ruta=ruta):
                self.assertTrue(servicio.ruta_cruda_valida(ruta))

    def test_rutas_crudas_invalidas(self):
        for ruta in (
            "",
            "salud",
            "/incidentes/../x",
            "/%2e%2e/indice.json",
            "/incidentes/%2E%2E/x",
            "//incidentes",
            "/incidentes/INC-2026-001.json",
            "/incidentes/INC%2D2026%2D001",
            "/a b",
            "/a.b",
            "/ñ",
            "/a?x=1",
        ):
            with self.subTest(ruta=ruta):
                self.assertFalse(servicio.ruta_cruda_valida(ruta))

    def test_reconocer_ruta(self):
        self.assertEqual(servicio.reconocer_ruta("/salud"), ("salud", None))
        self.assertEqual(servicio.reconocer_ruta("/incidentes"), ("listado", None))
        self.assertEqual(
            servicio.reconocer_ruta("/incidentes/INC-2026-001"),
            ("ficha", "INC-2026-001"),
        )
        self.assertEqual(
            servicio.reconocer_ruta("/equipos/42/incidentes"),
            ("equipos", "42"),
        )
        for ruta in (
            "/",
            "/incidentes/",
            "/incidentes/a/b",
            "/equipos/abc",
            "/equipos/42",
            "/equipos/42/otro",
        ):
            with self.subTest(ruta=ruta):
                self.assertEqual(servicio.reconocer_ruta(ruta), ("desconocida", None))

    def test_codigo_incidente(self):
        for codigo in ("INC-2026-001", "INC-2026-00001", "INC-9999-123"):
            self.assertTrue(servicio.codigo_valido(codigo))
        for codigo in (
            "INC-26-1",
            "INC-2026-01",
            "INC-2026-000001",
            "inc-2026-001",
            "INC-2026-001.json",
            "INC-2026-abc",
            "",
        ):
            self.assertFalse(servicio.codigo_valido(codigo))

    def test_id_equipo(self):
        self.assertEqual(servicio.validar_id_equipo("1"), 1)
        self.assertEqual(servicio.validar_id_equipo("1234567890"), 1234567890)
        for valor in ("0", "01", "-1", "abc", "12345678901", "", "1.0"):
            with self.subTest(valor=valor):
                with self.assertRaises(servicio.ErrorParametro):
                    servicio.validar_id_equipo(valor)


class PruebasFiltros(unittest.TestCase):
    def test_parametros_por_defecto(self):
        filtros = servicio.validar_filtros({}, servicio.PARAMETROS_LISTADO)
        self.assertIsNone(filtros.estado)
        self.assertIsNone(filtros.equipo)
        self.assertIsNone(filtros.desde)
        self.assertIsNone(filtros.hasta)
        self.assertIsNone(filtros.q)
        self.assertEqual(filtros.pagina, 1)
        self.assertEqual(filtros.por_pagina, 50)

    def test_filtros_validos(self):
        filtros = servicio.validar_filtros(
            {
                "estado": "abierto",
                "equipo": "7",
                "desde": "2024-02-29",
                "hasta": "2024-02-29",
                "q": "x" * 200,
                "pagina": "3",
                "por_pagina": "200",
            },
            servicio.PARAMETROS_LISTADO,
        )
        self.assertEqual(filtros.estado, "abierto")
        self.assertEqual(filtros.equipo, 7)
        self.assertEqual(filtros.desde, "2024-02-29")
        self.assertEqual(filtros.hasta, "2024-02-29")
        self.assertEqual(filtros.q, "x" * 200)
        self.assertEqual(filtros.pagina, 3)
        self.assertEqual(filtros.por_pagina, 200)

    def test_estado_invalido(self):
        for valor in ("", "ABIERTO", "otro", "abierto "):
            with self.subTest(valor=valor):
                with self.assertRaises(servicio.ErrorParametro):
                    servicio.validar_filtros({"estado": valor}, servicio.PARAMETROS_LISTADO)

    def test_fechas_invalidas_y_rango_invertido(self):
        for params in (
            {"desde": "2026-02-30"},
            {"hasta": "2026-13-01"},
            {"desde": "2026-2-01"},
            {"hasta": ""},
            {"desde": "2026-03-02", "hasta": "2026-03-01"},
        ):
            with self.subTest(params=params):
                with self.assertRaises(servicio.ErrorParametro):
                    servicio.validar_filtros(params, servicio.PARAMETROS_LISTADO)

    def test_q_vacio_es_sin_filtro_y_201_es_invalido(self):
        self.assertIsNone(servicio.validar_filtros({"q": ""}, servicio.PARAMETROS_LISTADO).q)
        with self.assertRaises(servicio.ErrorParametro):
            servicio.validar_filtros({"q": "x" * 201}, servicio.PARAMETROS_LISTADO)

    def test_paginacion_invalida(self):
        for params in (
            {"pagina": "0"},
            {"pagina": "-1"},
            {"pagina": "x"},
            {"pagina": "1.5"},
            {"pagina": ""},
            {"pagina": "9" * 5000},
            {"por_pagina": "0"},
            {"por_pagina": "201"},
            {"por_pagina": "x"},
            {"por_pagina": ""},
        ):
            with self.subTest(params=params):
                with self.assertRaises(servicio.ErrorParametro):
                    servicio.validar_filtros(params, servicio.PARAMETROS_LISTADO)

    def test_parametro_desconocido(self):
        with self.assertRaises(servicio.ErrorParametro):
            servicio.validar_filtros({"otro": "1"}, servicio.PARAMETROS_LISTADO)
        with self.assertRaises(servicio.ErrorParametro):
            servicio.validar_filtros({"equipo": "1"}, servicio.PARAMETROS_EQUIPOS)

    def test_query_repetida(self):
        with self.assertRaises(servicio.ErrorParametro):
            servicio.parsear_query("estado=abierto&estado=cerrado")
        with self.assertRaises(servicio.ErrorParametro):
            servicio.parsear_query("q=a&%71=b")
        self.assertEqual(
            servicio.parsear_query("q=hola+mundo&estado=abierto"),
            {"q": "hola mundo", "estado": "abierto"},
        )


if __name__ == "__main__":
    unittest.main()
