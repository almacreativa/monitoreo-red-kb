import hashlib
import io
import re
import sys
import tempfile
import unittest
from contextlib import redirect_stderr, redirect_stdout
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import _captura
from apoyo import (
    TOKEN,
    LibreNMSFalso,
    crear_almacen_basico,
    crear_token,
    peticion,
    servicio_http,
)

PATRON = re.compile(
    r"^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z "
    r"token=([0-9]{1,20}|-) (GET|POST|PUT|DELETE|HEAD) (\S+) ([0-9]{3})$"
)


class PruebasAuditoria(unittest.TestCase):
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

    def _lineas_nuevas(self, marca: int) -> list[str]:
        texto = _captura.stdout_desde(marca)
        return [linea for linea in texto.splitlines() if linea]

    def test_auditoria_formato_token_12_metodo_ruta_sin_query_y_estado(self):
        marca = _captura.marca_stdout()
        respuesta = peticion(self.base, "/incidentes?estado=abierto")
        self.assertEqual(respuesta.estado, 200)
        lineas = self._lineas_nuevas(marca)
        self.assertEqual(len(lineas), 1, lineas)
        self.assertRegex(
            lineas[0],
            r"^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z "
            r"token=12 GET /incidentes 200$",
        )
        self.assertNotIn("?", lineas[0])

    def test_auditoria_escribe_una_linea_para_salud_y_errores(self):
        casos = [
            ("/salud", "GET", None, 200, "token=- GET /salud 200"),
            ("/x?y=1", "POST", TOKEN, 405, "token=12 POST /x 405"),
            (
                "/incidentes/INC-26-1",
                "GET",
                TOKEN,
                400,
                "token=12 GET /incidentes/INC-26-1 400",
            ),
            ("/no-existe", "GET", TOKEN, 404, "token=12 GET /no-existe 404"),
            ("/incidentes", "GET", "abc", 401, "token=- GET /incidentes 401"),
        ]
        for ruta, metodo, token, esperado, sufijo in casos:
            with self.subTest(ruta=ruta, metodo=metodo):
                marca = _captura.marca_stdout()
                respuesta = peticion(
                    self.base, ruta, metodo=metodo, token=token
                )
                self.assertEqual(respuesta.estado, esperado)
                lineas = self._lineas_nuevas(marca)
                self.assertEqual(len(lineas), 1, lineas)
                self.assertRegex(lineas[0], PATRON)
                self.assertTrue(lineas[0].endswith(" " + sufijo), lineas[0])

    def test_auditoria_no_expone_token_entero_secreto_ni_hash(self):
        token = crear_token(88, "S3cr3t0MuyLargoDePrueba")
        secreto = token.split("|", 1)[1]
        huella = hashlib.sha256(token.encode("utf-8")).hexdigest()
        salida = io.StringIO()
        errores = io.StringIO()
        with redirect_stdout(salida), redirect_stderr(errores):
            respuesta = peticion(self.base, "/incidentes", token=token)
            invalido = peticion(
                self.base, "/incidentes", token="abc|SecretoQueNoVaAlLog123456"
            )
        self.assertEqual(respuesta.estado, 200)
        self.assertEqual(invalido.estado, 401)
        texto = salida.getvalue() + errores.getvalue()
        for prohibido in (
            token,
            secreto,
            huella,
            "abc|SecretoQueNoVaAlLog123456",
            "SecretoQueNoVaAlLog123456",
        ):
            self.assertNotIn(prohibido, texto)
        self.assertIn("token=88 GET /incidentes 200", salida.getvalue())
        self.assertIn("token=- GET /incidentes 401", salida.getvalue())
        self.assertEqual(errores.getvalue(), "")

    def test_auditoria_no_emite_log_por_defecto_de_http_server_en_stderr(self):
        salida = io.StringIO()
        errores = io.StringIO()
        with redirect_stdout(salida), redirect_stderr(errores):
            respuesta = peticion(self.base, "/incidentes")
        self.assertEqual(respuesta.estado, 200)
        self.assertEqual(errores.getvalue(), "")
        lineas = [linea for linea in salida.getvalue().splitlines() if linea]
        self.assertEqual(len(lineas), 1, lineas)
        self.assertRegex(lineas[0], PATRON)


if __name__ == "__main__":
    unittest.main()


class PruebasAuditoriaEndurecida(unittest.TestCase):
    """Ajustes de integración: método saneado y conexiones con timeout."""

    def test_metodo_con_caracteres_de_control_no_entra_al_log(self):
        import servicio
        linea = servicio.formatear_auditoria(None, "G\x1b[2JET\nfalso", "/salud", 405)
        self.assertNotIn("\x1b", linea)
        self.assertNotIn("\n", linea)
        self.assertIn(" ? /salud 405", linea)

    def test_metodos_normales_se_registran(self):
        import servicio
        for metodo in ("GET", "POST", "DELETE", "PROPFIND"):
            self.assertIn(" %s /x 200" % metodo, servicio.formatear_auditoria(None, metodo, "/x", 200))

    def test_manejador_tiene_timeout_de_conexion(self):
        import servicio
        self.assertIsNotNone(servicio.Manejador.timeout)
        self.assertLessEqual(servicio.Manejador.timeout, 30)
