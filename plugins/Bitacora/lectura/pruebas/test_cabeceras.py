import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from apoyo import (
    TOKEN,
    LibreNMSFalso,
    crear_almacen_basico,
    crear_token,
    peticion,
    servicio_http,
)


class PruebasCabeceras(unittest.TestCase):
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
            self.falso.codigo = 200
            self.falso.demora = 0.0
            self.falso.llamadas = 0

    def _afirmar_cabeceras(self, respuesta):
        self.assertEqual(
            respuesta.cabecera("Content-Type"),
            "application/json; charset=utf-8",
        )
        self.assertEqual(respuesta.cabecera("Cache-Control"), "no-store")

    def test_cabeceras_y_utf8_en_exito_con_acentos(self):
        for ruta in ("/incidentes", "/incidentes/INC-2026-001", "/salud"):
            with self.subTest(ruta=ruta):
                respuesta = peticion(self.base, ruta)
                self.assertEqual(respuesta.estado, 200)
                self._afirmar_cabeceras(respuesta)
                self.assertIn("application/json", respuesta.cabecera("Content-Type"))
        listado = peticion(self.base, "/incidentes")
        self.assertIn("Caída del enlace".encode("utf-8"), listado.cuerpo)
        self.assertNotIn(b"\\u00", listado.cuerpo)
        self.assertEqual(
            listado.json()["incidentes"][0]["titulo"],
            "Caída del enlace principal",
        )
        ficha = peticion(self.base, "/incidentes/INC-2026-001")
        self.assertEqual(
            ficha.json()["resumen"]["equipos"][0]["nombre"],
            "Borde-Norte.ejemplo.test",
        )
        self.assertIn("Caída del enlace".encode("utf-8"), ficha.cuerpo)

    def test_cabeceras_y_utf8_en_errores_400_401_404_405(self):
        casos = [
            ("/incidentes?estado=mal", "GET", TOKEN, 400),
            ("/incidentes", "GET", None, 401),
            ("/no-existe", "GET", TOKEN, 404),
            ("/incidentes", "POST", TOKEN, 405),
        ]
        for ruta, metodo, token, esperado in casos:
            with self.subTest(ruta=ruta, metodo=metodo, estado=esperado):
                respuesta = peticion(
                    self.base, ruta, metodo=metodo, token=token
                )
                self.assertEqual(respuesta.estado, esperado)
                self._afirmar_cabeceras(respuesta)
                self.assertIn("error", respuesta.json())
        respuesta = peticion(self.base, "/incidentes/INC-26-1")
        self.assertEqual(respuesta.estado, 400)
        self._afirmar_cabeceras(respuesta)
        self.assertIn("Código".encode("utf-8"), respuesta.cuerpo)
        metodo = peticion(self.base, "/x", metodo="POST")
        self._afirmar_cabeceras(metodo)
        self.assertIn("Método no permitido".encode("utf-8"), metodo.cuerpo)

    def test_cabeceras_y_utf8_en_error_503(self):
        token = crear_token(77)
        with self.falso.lock:
            self.falso.codigo = 500
        respuesta = peticion(self.base, "/incidentes", token=token)
        self.assertEqual(respuesta.estado, 503)
        self._afirmar_cabeceras(respuesta)
        self.assertIn("error", respuesta.json())
        self.assertIn("autorización".encode("utf-8"), respuesta.cuerpo)


if __name__ == "__main__":
    unittest.main()
