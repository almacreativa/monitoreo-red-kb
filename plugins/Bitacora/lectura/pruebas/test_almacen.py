import json
import os
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import servicio
from apoyo import (
    crear_almacen,
    crear_almacen_basico,
    elemento_basico,
    incidente_basico,
    instantanea_almacen,
    librenms_falso,
    peticion,
    servicio_http,
)


class PruebasAlmacen(unittest.TestCase):
    def _iniciar(self, raiz, falso, **opciones):
        gestor = servicio_http(raiz, falso.url, **opciones)
        base, _ = gestor.__enter__()
        self.addCleanup(gestor.__exit__, None, None, None)
        return base

    def _temporal(self):
        temporal = tempfile.TemporaryDirectory()
        self.addCleanup(temporal.cleanup)
        return Path(temporal.name)

    def test_salud_sin_autorizacion_da_200_ok_true_con_indice_valido(self):
        raiz = crear_almacen_basico(self._temporal())
        with librenms_falso() as falso:
            base = self._iniciar(raiz, falso)
            respuesta = peticion(base, "/salud", token=None)
            self.assertEqual(respuesta.estado, 200)
            self.assertEqual(respuesta.json(), {"ok": True})
            self.assertEqual(falso.llamadas_actuales(), 0)

    def test_sin_indice_json_da_503_en_listado_ficha_y_salud_ok_false(self):
        raiz = self._temporal()
        with librenms_falso() as falso:
            base = self._iniciar(raiz, falso)
            salud = peticion(base, "/salud", token=None)
            self.assertEqual(salud.estado, 503)
            self.assertEqual(salud.json(), {"ok": False})
            listado = peticion(base, "/incidentes")
            self.assertEqual(listado.estado, 503)
            self.assertEqual(
                listado.json()["error"], "El almacén no está disponible"
            )
            ficha = peticion(base, "/incidentes/INC-2026-001")
            self.assertEqual(ficha.estado, 503)
            self.assertEqual(ficha.json()["error"], "El almacén no está disponible")

    def test_indice_con_json_roto_da_503_y_salud_ok_false(self):
        raiz = self._temporal()
        (raiz / "indice.json").write_text("{esto no es json", encoding="utf-8")
        with librenms_falso() as falso:
            base = self._iniciar(raiz, falso)
            salud = peticion(base, "/salud", token=None)
            self.assertEqual(salud.estado, 503)
            self.assertEqual(salud.json(), {"ok": False})
            listado = peticion(base, "/incidentes")
            self.assertEqual(listado.estado, 503)
            self.assertEqual(
                listado.json()["error"], "El almacén no está disponible"
            )
            ficha = peticion(base, "/incidentes/INC-2026-001")
            self.assertEqual(ficha.estado, 503)

    def test_indice_que_no_es_objeto_json_da_503(self):
        raiz = self._temporal()
        (raiz / "indice.json").write_text("[]", encoding="utf-8")
        with librenms_falso() as falso:
            base = self._iniciar(raiz, falso)
            self.assertEqual(peticion(base, "/salud", token=None).estado, 503)
            self.assertEqual(peticion(base, "/incidentes").estado, 503)

    def test_incidente_danado_da_500_en_ficha_y_se_omite_con_aviso_en_listado(self):
        raiz = self._temporal()
        indice = {
            "INC-2026-001": elemento_basico("INC-2026-001"),
            "INC-2026-002": elemento_basico("INC-2026-002"),
        }
        crear_almacen(
            raiz,
            indice=indice,
            incidentes={"INC-2026-001": incidente_basico("INC-2026-001")},
        )
        (raiz / "incidentes" / "INC-2026-002.json").write_text(
            '{"codigo": "INC-2026-002", ', encoding="utf-8"
        )
        with librenms_falso() as falso:
            base = self._iniciar(raiz, falso)
            ficha = peticion(base, "/incidentes/INC-2026-002")
            self.assertEqual(ficha.estado, 500)
            self.assertIn("error", ficha.json())
            listado = peticion(base, "/incidentes")
            self.assertEqual(listado.estado, 200)
            datos = listado.json()
            self.assertEqual(datos["total"], 1)
            self.assertEqual(
                [item["codigo"] for item in datos["incidentes"]],
                ["INC-2026-001"],
            )
            self.assertEqual(
                datos["avisos"],
                ["INC-2026-002: no se pudo leer el archivo; se omite"],
            )

    def test_archivo_faltante_se_omite_con_aviso_en_listado(self):
        raiz = self._temporal()
        indice = {
            "INC-2026-001": elemento_basico("INC-2026-001"),
            "INC-2026-002": elemento_basico("INC-2026-002"),
        }
        crear_almacen(
            raiz,
            indice=indice,
            incidentes={"INC-2026-001": incidente_basico("INC-2026-001")},
        )
        with librenms_falso() as falso:
            base = self._iniciar(raiz, falso)
            listado = peticion(base, "/incidentes")
            self.assertEqual(listado.estado, 200)
            datos = listado.json()
            self.assertEqual(datos["total"], 1)
            self.assertEqual(
                datos["avisos"],
                ["INC-2026-002: no se pudo leer el archivo; se omite"],
            )

    def test_ficha_con_codigo_distinto_en_el_archivo_da_500(self):
        raiz = self._temporal()
        crear_almacen(
            raiz,
            indice={"INC-2026-002": elemento_basico("INC-2026-002")},
            incidentes={"INC-2026-002": incidente_basico("INC-2026-001")},
        )
        with librenms_falso() as falso:
            base = self._iniciar(raiz, falso)
            respuesta = peticion(base, "/incidentes/INC-2026-002")
            self.assertEqual(respuesta.estado, 500)

    def test_ficha_con_json_valido_que_no_es_objeto_da_500(self):
        raiz = self._temporal()
        crear_almacen(
            raiz,
            indice={"INC-2026-001": elemento_basico("INC-2026-001")},
        )
        (raiz / "incidentes" / "INC-2026-001.json").write_text(
            "[1, 2, 3]", encoding="utf-8"
        )
        with librenms_falso() as falso:
            base = self._iniciar(raiz, falso)
            respuesta = peticion(base, "/incidentes/INC-2026-001")
            self.assertEqual(respuesta.estado, 500)

    def test_servicio_no_modifica_el_almacen(self):
        raiz = self._temporal()
        indice = {
            "INC-2026-001": elemento_basico("INC-2026-001"),
            "INC-2026-002": elemento_basico("INC-2026-002"),
            "INC-2026-003": elemento_basico("INC-2026-003"),
        }
        crear_almacen(
            raiz,
            indice=indice,
            incidentes={
                "INC-2026-001": incidente_basico("INC-2026-001"),
                "INC-2026-003": incidente_basico(
                    "INC-2026-003", texto="Afecta a Borde-Norte.ejemplo.test"
                ),
            },
        )
        (raiz / "incidentes" / "INC-2026-002.json").write_text(
            "[json roto", encoding="utf-8"
        )
        antes = instantanea_almacen(raiz)
        with librenms_falso() as falso:
            base = self._iniciar(raiz, falso)
            peticiones = [
                ("/salud", None),
                ("/incidentes", None),
                ("/incidentes?estado=abierto&equipo=7", None),
                ("/incidentes?q=borde-norte", None),
                ("/incidentes/INC-2026-001", None),
                ("/incidentes/INC-2026-002", None),
                ("/incidentes/INC-2026-999", None),
                ("/incidentes?por_pagina=0", None),
            ]
            for ruta, token in peticiones:
                peticion(base, ruta, token=token)
        despues = instantanea_almacen(raiz)
        self.assertEqual(antes, despues)

    def test_chmod_000_invalida_cache_de_ficha(self):
        if os.geteuid() == 0:
            self.skipTest("root puede leer un archivo con chmod 000")
        raiz = crear_almacen_basico(self._temporal())
        ruta = raiz / "incidentes" / "INC-2026-001.json"
        modo_original = ruta.stat().st_mode & 0o777
        self.addCleanup(os.chmod, ruta, modo_original)
        with librenms_falso() as falso:
            base = self._iniciar(raiz, falso)
            ficha = peticion(base, "/incidentes/INC-2026-001")
            self.assertEqual(ficha.estado, 200)
            os.chmod(ruta, 0)
            ficha = peticion(base, "/incidentes/INC-2026-001")
            self.assertEqual(ficha.estado, 500)
            listado = peticion(base, "/incidentes")
            self.assertEqual(listado.estado, 200)
            datos = listado.json()
            self.assertEqual(datos["total"], 0)
            self.assertEqual(
                datos["avisos"],
                ["INC-2026-001: no se pudo leer el archivo; se omite"],
            )
            os.chmod(ruta, modo_original)
            ficha = peticion(base, "/incidentes/INC-2026-001")
            self.assertEqual(ficha.estado, 200)

    def test_reemplazo_atomico_mismo_tamano_y_mtime_invalida_cache(self):
        raiz = crear_almacen_basico(self._temporal())
        ruta = raiz / "incidentes" / "INC-2026-001.json"
        texto_nuevo = "Contenido reemplazado!!!!"
        nuevo = incidente_basico("INC-2026-001", texto=texto_nuevo)
        nuevo_temporal = ruta.with_name("INC-2026-001.json.tmp")
        nuevo_temporal.write_text(
            json.dumps(nuevo, ensure_ascii=False), encoding="utf-8"
        )
        original = ruta.stat()
        self.assertEqual(nuevo_temporal.stat().st_size, original.st_size)
        os.utime(
            nuevo_temporal,
            ns=(original.st_atime_ns, original.st_mtime_ns),
        )
        with librenms_falso() as falso:
            base = self._iniciar(raiz, falso)
            ficha = peticion(base, "/incidentes/INC-2026-001")
            self.assertEqual(ficha.estado, 200)
            os.replace(nuevo_temporal, ruta)
            self.assertNotEqual(ruta.stat().st_ino, original.st_ino)
            ficha = peticion(base, "/incidentes/INC-2026-001")
            self.assertEqual(ficha.estado, 200)
            entradas = ficha.json()["incidente"]["entradas"]
            self.assertEqual(entradas[0]["texto"], texto_nuevo)


if __name__ == "__main__":
    unittest.main()
