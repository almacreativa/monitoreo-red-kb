import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import _captura
from apoyo import (
    TOKEN,
    LibreNMSFalso,
    crear_almacen_basico,
    peticion,
    servicio_http,
)


class PruebasRutasYMetodos(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.temporal = tempfile.TemporaryDirectory()
        raiz = crear_almacen_basico(cls.temporal.name)
        cls.falso = LibreNMSFalso()
        cls.gestor = servicio_http(raiz, cls.falso.url)
        cls.base, _ = cls.gestor.__enter__()

    @classmethod
    def tearDownClass(cls):
        cls.gestor.__exit__(None, None, None)
        cls.falso.cerrar()
        cls.temporal.cleanup()

    def setUp(self):
        with self.falso.lock:
            self.falso.llamadas = 0
            self.falso.ultimo_token = None
            self.falso.codigo = 200
            self.falso.demora = 0.0

    def test_token_ausente_da_401_y_cero_llamadas_a_librenms(self):
        respuesta = peticion(self.base, "/incidentes", token=None)
        self.assertEqual(respuesta.estado, 401)
        self.assertEqual(self.falso.llamadas_actuales(), 0)

    def test_token_abc_da_401_y_cero_llamadas_a_librenms(self):
        respuesta = peticion(self.base, "/incidentes", token="abc")
        self.assertEqual(respuesta.estado, 401)
        self.assertEqual(self.falso.llamadas_actuales(), 0)

    def test_token_1_corto_da_401_y_cero_llamadas_a_librenms(self):
        _captura.registrar_token("1|corto")
        respuesta = peticion(self.base, "/incidentes", token="1|corto")
        self.assertEqual(respuesta.estado, 401)
        self.assertEqual(self.falso.llamadas_actuales(), 0)

    def test_token_x_cuarenta_letras_da_401_y_cero_llamadas_a_librenms(self):
        token = "x|" + "A" * 40
        _captura.registrar_token(token)
        respuesta = peticion(self.base, "/incidentes", token=token)
        self.assertEqual(respuesta.estado, 401)
        self.assertEqual(self.falso.llamadas_actuales(), 0)

    def test_ruta_incidentes_punto_punto_x_da_400(self):
        self.assertEqual(peticion(self.base, "/incidentes/../x").estado, 400)

    def test_ruta_porcentaje_2e_2e_indice_json_da_400(self):
        self.assertEqual(
            peticion(self.base, "/%2e%2e/indice.json").estado, 400
        )

    def test_ruta_doble_barra_incidentes_da_400(self):
        self.assertEqual(peticion(self.base, "//incidentes").estado, 400)

    def test_ruta_ficha_con_extension_json_da_400(self):
        self.assertEqual(
            peticion(self.base, "/incidentes/INC-2026-001.json").estado, 400
        )

    def test_codigo_inc_26_1_da_400(self):
        self.assertEqual(
            peticion(self.base, "/incidentes/INC-26-1").estado, 400
        )

    def test_ficha_inexistente_inc_2026_999_da_404(self):
        respuesta = peticion(self.base, "/incidentes/INC-2026-999")
        self.assertEqual(respuesta.estado, 404)
        self.assertIn("error", respuesta.json())

    def test_equipos_id_no_entero_da_400(self):
        self.assertEqual(
            peticion(self.base, "/equipos/abc/incidentes").estado, 400
        )

    def test_ruta_desconocida_da_404(self):
        respuesta = peticion(self.base, "/no-existe")
        self.assertEqual(respuesta.estado, 404)
        self.assertIn("error", respuesta.json())

    def test_metodos_post_put_delete_head_dan_405_con_allow_get(self):
        for metodo in ("POST", "PUT", "DELETE", "HEAD"):
            with self.subTest(metodo=metodo):
                respuesta = peticion(
                    self.base, "/incidentes?estado=abierto", metodo=metodo
                )
                self.assertEqual(respuesta.estado, 405)
                self.assertEqual(respuesta.cabecera("Allow"), "GET")
                self.assertEqual(
                    respuesta.cabecera("Content-Type"),
                    "application/json; charset=utf-8",
                )
                self.assertEqual(respuesta.cabecera("Cache-Control"), "no-store")
                if metodo == "HEAD":
                    self.assertEqual(respuesta.cuerpo, b"")
                else:
                    self.assertIn("error", respuesta.json())
        self.assertEqual(self.falso.llamadas_actuales(), 0)

    def test_metodo_no_get_en_ruta_mala_o_desconocida_igual_da_405(self):
        for ruta in ("/incidentes/../x", "/no-existe"):
            with self.subTest(ruta=ruta):
                respuesta = peticion(self.base, ruta, metodo="POST")
                self.assertEqual(respuesta.estado, 405)
                self.assertEqual(respuesta.cabecera("Allow"), "GET")


if __name__ == "__main__":
    unittest.main()
