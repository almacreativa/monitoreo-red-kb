import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import servicio
from apoyo import (
    TOKEN,
    LibreNMSFalso,
    RelojFalso,
    crear_almacen_basico,
    crear_token,
    librenms_falso,
    peticion,
    servicio_http,
)


class PruebasAutorizacionHTTP(unittest.TestCase):
    def _base_url(self, url, **opciones):
        temporal = tempfile.TemporaryDirectory()
        self.addCleanup(temporal.cleanup)
        almacen = crear_almacen_basico(temporal.name)
        gestor = servicio_http(almacen, url, **opciones)
        base, _ = gestor.__enter__()
        self.addCleanup(gestor.__exit__, None, None, None)
        return base

    def _base(self, falso, **opciones):
        return self._base_url(falso.url, **opciones)

    def test_librenms_responde_200_da_200_con_datos(self):
        with librenms_falso() as falso:
            base = self._base(falso)
            respuesta = peticion(base, "/incidentes")
            self.assertEqual(respuesta.estado, 200)
            datos = respuesta.json()
            self.assertEqual(datos["total"], 1)
            self.assertEqual(datos["incidentes"][0]["codigo"], "INC-2026-001")
            self.assertEqual(falso.llamadas_actuales(), 1)
            self.assertEqual(falso.ultimo_token, TOKEN)

    def test_librenms_responde_401_da_401(self):
        with librenms_falso() as falso:
            falso.configurar(codigo=401)
            base = self._base(falso)
            respuesta = peticion(base, "/incidentes")
            self.assertEqual(respuesta.estado, 401)
            self.assertIn("error", respuesta.json())
            self.assertEqual(falso.llamadas_actuales(), 1)

    def test_librenms_responde_403_da_403(self):
        with librenms_falso() as falso:
            falso.configurar(codigo=403)
            base = self._base(falso)
            respuesta = peticion(base, "/incidentes")
            self.assertEqual(respuesta.estado, 403)
            self.assertIn("error", respuesta.json())
            self.assertEqual(falso.llamadas_actuales(), 1)

    def test_librenms_responde_500_da_503(self):
        with librenms_falso() as falso:
            falso.configurar(codigo=500)
            base = self._base(falso)
            respuesta = peticion(base, "/incidentes")
            self.assertEqual(respuesta.estado, 503)
            self.assertIn("error", respuesta.json())
            self.assertEqual(falso.llamadas_actuales(), 1)

    def test_librenms_responde_302_sin_seguir_redireccion_da_503(self):
        with librenms_falso() as falso:
            falso.configurar(codigo=302)
            base = self._base(falso)
            respuesta = peticion(base, "/incidentes")
            self.assertEqual(respuesta.estado, 503)
            self.assertEqual(falso.llamadas_actuales(), 1)

    def test_librenms_responde_404_da_503(self):
        with librenms_falso() as falso:
            falso.configurar(codigo=404)
            base = self._base(falso)
            respuesta = peticion(base, "/incidentes")
            self.assertEqual(respuesta.estado, 503)
            self.assertEqual(falso.llamadas_actuales(), 1)

    def test_demora_mayor_al_timeout_inyectado_da_503(self):
        with librenms_falso() as falso:
            falso.configurar(demora=0.6)
            base = self._base(falso, timeout_librenms=0.15)
            respuesta = peticion(base, "/incidentes")
            self.assertEqual(respuesta.estado, 503)
            self.assertEqual(falso.llamadas_actuales(), 1)

    def test_librenms_apagado_puerto_cerrado_da_503(self):
        falso = LibreNMSFalso()
        url = falso.url
        falso.cerrar()
        base = self._base_url(url, timeout_librenms=0.5)
        respuesta = peticion(base, "/incidentes")
        self.assertEqual(respuesta.estado, 503)

    def test_timeout_por_defecto_es_tres_segundos(self):
        autorizador = servicio.Autorizador("http://127.0.0.1:9")
        self.assertEqual(autorizador.timeout, 3.0)

    def test_dos_peticiones_con_mismo_token_hacen_una_sola_llamada_a_librenms(self):
        with librenms_falso() as falso:
            base = self._base(falso)
            primera = peticion(base, "/incidentes")
            segunda = peticion(base, "/incidentes")
            self.assertEqual(primera.estado, 200)
            self.assertEqual(segunda.estado, 200)
            self.assertEqual(falso.llamadas_actuales(), 1)

    def test_cache_200_vence_a_los_60_segundos(self):
        reloj = RelojFalso()
        with librenms_falso() as falso:
            base = self._base(falso, reloj=reloj)
            self.assertEqual(peticion(base, "/incidentes").estado, 200)
            self.assertEqual(falso.llamadas_actuales(), 1)
            reloj.avanzar(59)
            self.assertEqual(peticion(base, "/incidentes").estado, 200)
            self.assertEqual(falso.llamadas_actuales(), 1)
            reloj.avanzar(1)
            self.assertEqual(peticion(base, "/incidentes").estado, 200)
            self.assertEqual(falso.llamadas_actuales(), 2)

    def test_cache_401_vence_a_los_10_segundos(self):
        reloj = RelojFalso()
        with librenms_falso() as falso:
            falso.configurar(codigo=401)
            base = self._base(falso, reloj=reloj)
            self.assertEqual(peticion(base, "/incidentes").estado, 401)
            self.assertEqual(falso.llamadas_actuales(), 1)
            reloj.avanzar(9)
            self.assertEqual(peticion(base, "/incidentes").estado, 401)
            self.assertEqual(falso.llamadas_actuales(), 1)
            reloj.avanzar(1)
            self.assertEqual(peticion(base, "/incidentes").estado, 401)
            self.assertEqual(falso.llamadas_actuales(), 2)

    def test_cache_403_vence_a_los_10_segundos(self):
        reloj = RelojFalso()
        with librenms_falso() as falso:
            falso.configurar(codigo=403)
            base = self._base(falso, reloj=reloj)
            self.assertEqual(peticion(base, "/incidentes").estado, 403)
            self.assertEqual(falso.llamadas_actuales(), 1)
            reloj.avanzar(9)
            self.assertEqual(peticion(base, "/incidentes").estado, 403)
            self.assertEqual(falso.llamadas_actuales(), 1)
            reloj.avanzar(1)
            self.assertEqual(peticion(base, "/incidentes").estado, 403)
            self.assertEqual(falso.llamadas_actuales(), 2)

    def test_un_503_no_se_guarda_en_cache(self):
        reloj = RelojFalso()
        with librenms_falso() as falso:
            falso.configurar(codigo=500)
            base = self._base(falso, reloj=reloj)
            self.assertEqual(peticion(base, "/incidentes").estado, 503)
            self.assertEqual(falso.llamadas_actuales(), 1)
            falso.configurar(codigo=200)
            self.assertEqual(peticion(base, "/incidentes").estado, 200)
            self.assertEqual(falso.llamadas_actuales(), 2)
            self.assertEqual(peticion(base, "/incidentes").estado, 200)
            self.assertEqual(falso.llamadas_actuales(), 2)

    def test_cache_del_servicio_respeta_limite_configurado(self):
        with librenms_falso() as falso:
            base = self._base(falso, max_cache_autorizacion=2)
            token_a = crear_token(21)
            token_b = crear_token(22)
            token_c = crear_token(23)
            for token in (token_a, token_b, token_c):
                self.assertEqual(peticion(base, "/incidentes", token=token).estado, 200)
            self.assertEqual(falso.llamadas_actuales(), 3)
            self.assertEqual(peticion(base, "/incidentes", token=token_a).estado, 200)
            self.assertEqual(falso.llamadas_actuales(), 4)
            self.assertEqual(peticion(base, "/incidentes", token=token_c).estado, 200)
            self.assertEqual(falso.llamadas_actuales(), 4)


class PruebasCacheAutorizacion(unittest.TestCase):
    def test_limite_por_defecto_es_1000_entradas(self):
        reloj = RelojFalso()
        cache = servicio.CacheAutorizacion(maximo=1000, reloj=reloj)
        for numero in range(1000):
            cache.guardar(f"clave-{numero}", 200)
        self.assertEqual(cache.tamano(), 1000)
        cache.guardar("clave-1000", 200)
        self.assertEqual(cache.tamano(), 1000)
        self.assertIsNone(cache.obtener("clave-0"))
        self.assertEqual(cache.obtener("clave-1"), 200)
        self.assertEqual(cache.obtener("clave-1000"), 200)

    def test_servicio_usa_cache_de_1000_por_defecto(self):
        config = servicio.Config(bitacora_dir="/tmp", librenms_url="http://127.0.0.1:9")
        servicio_local = servicio.Servicio(config)
        self.assertEqual(servicio_local.autorizador.cache.maximo, 1000)

    def test_al_llenarse_tira_primero_las_vencidas_y_despues_las_mas_viejas(self):
        reloj = RelojFalso()
        cache = servicio.CacheAutorizacion(maximo=2, reloj=reloj)
        cache.guardar("vencida", 200)
        reloj.avanzar(55)
        cache.guardar("vigente", 200)
        reloj.avanzar(10)
        cache.guardar("nueva", 200)
        self.assertEqual(cache.tamano(), 2)
        self.assertIsNone(cache.obtener("vencida"))
        self.assertEqual(cache.obtener("vigente"), 200)
        self.assertEqual(cache.obtener("nueva"), 200)

    def test_un_503_no_se_guarda_en_cache(self):
        cache = servicio.CacheAutorizacion()
        cache.guardar("clave", 503)
        self.assertIsNone(cache.obtener("clave"))
        self.assertEqual(cache.tamano(), 0)


if __name__ == "__main__":
    unittest.main()
