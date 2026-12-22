import sys
import tempfile
import unittest
from pathlib import Path
from urllib.parse import quote

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from apoyo import (
    LibreNMSFalso,
    crear_almacen,
    elemento_basico,
    incidente_basico,
    peticion,
    servicio_http,
)


def _armar_almacen(raiz):
    indice = {
        "INC-2026-003": elemento_basico(
            "INC-2026-003",
            titulo="Sin energía",
            estado="abierto",
            abierto="2026-03-20 09:30:00",
            equipos=[
                {"id": 7, "nombre": "Borde-Norte.ejemplo.test"},
                {"id": 9, "nombre": "Núcleo.ejemplo.test"},
            ],
            extra_indice={"marca": "conservar"},
        ),
        "INC-2026-002": elemento_basico(
            "INC-2026-002",
            titulo="Latencia alta",
            estado="cerrado",
            abierto="2026-03-10 12:00:00",
            cerrado="2026-03-10 13:00:00",
            segundos=3600,
            equipos=[{"id": 8, "nombre": "Acceso-Sur.ejemplo.test"}],
        ),
        "INC-2026-001": elemento_basico(
            "INC-2026-001",
            titulo="Caída del enlace",
            estado="abierto",
            abierto="2026-03-01 10:00:00",
            equipos=[{"id": 7, "nombre": "Borde-Norte.ejemplo.test"}],
        ),
    }
    incidentes = {
        "INC-2026-003": incidente_basico(
            "INC-2026-003", texto="Aviso de UPS en el nodo", extra_archivo=1
        ),
        "INC-2026-002": incidente_basico(
            "INC-2026-002", texto="Reinicio del colector"
        ),
        "INC-2026-001": incidente_basico(
            "INC-2026-001", texto="Se detecta corte de fibra"
        ),
    }
    return crear_almacen(raiz, indice=indice, incidentes=incidentes)


_SIN_ABIERTO = object()


def _armar_almacen_con_elementos(raiz, elementos):
    indice = {}
    incidentes = {}
    for codigo, abierto in elementos:
        elemento = elemento_basico(codigo)
        if abierto is _SIN_ABIERTO:
            del elemento["abierto"]
        else:
            elemento["abierto"] = abierto
        indice[codigo] = elemento
        incidentes[codigo] = incidente_basico(codigo)
    return crear_almacen(raiz, indice=indice, incidentes=incidentes)


class PruebasListado(unittest.TestCase):
    def _iniciar(self, raiz=None, **opciones):
        if raiz is None:
            temporal = tempfile.TemporaryDirectory()
            self.addCleanup(temporal.cleanup)
            raiz = _armar_almacen(Path(temporal.name))
        falso = LibreNMSFalso()
        self.addCleanup(falso.cerrar)
        gestor = servicio_http(raiz, falso.url, **opciones)
        base, _ = gestor.__enter__()
        self.addCleanup(gestor.__exit__, None, None, None)
        return base

    def _pedir_codigos(self, base, consulta=""):
        respuesta = peticion(base, "/incidentes" + consulta)
        self.assertEqual(respuesta.estado, 200, consulta)
        datos = respuesta.json()
        return datos, [item["codigo"] for item in datos["incidentes"]]

    def test_listado_sin_filtros_devuelve_todo_en_orden_del_indice(self):
        base = self._iniciar()
        datos, codigos = self._pedir_codigos(base)
        self.assertEqual(datos["total"], 3)
        self.assertEqual(datos["pagina"], 1)
        self.assertEqual(datos["por_pagina"], 50)
        self.assertEqual(datos["avisos"], [])
        self.assertEqual(codigos, ["INC-2026-003", "INC-2026-002", "INC-2026-001"])

    def test_listado_paginacion_total_y_pagina_fuera_de_rango(self):
        base = self._iniciar()
        primera = peticion(base, "/incidentes?por_pagina=2").json()
        self.assertEqual(primera["total"], 3)
        self.assertEqual(primera["pagina"], 1)
        self.assertEqual(primera["por_pagina"], 2)
        self.assertEqual(
            [i["codigo"] for i in primera["incidentes"]],
            ["INC-2026-003", "INC-2026-002"],
        )
        segunda = peticion(base, "/incidentes?por_pagina=2&pagina=2").json()
        self.assertEqual(segunda["total"], 3)
        self.assertEqual(segunda["pagina"], 2)
        self.assertEqual(
            [i["codigo"] for i in segunda["incidentes"]], ["INC-2026-001"]
        )
        fuera = peticion(base, "/incidentes?por_pagina=2&pagina=3").json()
        self.assertEqual(fuera["total"], 3)
        self.assertEqual(fuera["pagina"], 3)
        self.assertEqual(fuera["incidentes"], [])
        self.assertEqual(fuera["avisos"], [])

    def test_por_pagina_invalido_da_400(self):
        base = self._iniciar()
        for valor in ("0", "201", "x"):
            with self.subTest(valor=valor):
                respuesta = peticion(base, f"/incidentes?por_pagina={valor}")
                self.assertEqual(respuesta.estado, 400)
                self.assertIn("error", respuesta.json())

    def test_pagina_invalida_da_400(self):
        base = self._iniciar()
        for valor in ("0", "-1", "x"):
            with self.subTest(valor=valor):
                self.assertEqual(
                    peticion(base, f"/incidentes?pagina={valor}").estado, 400
                )

    def test_filtro_estado(self):
        base = self._iniciar()
        datos, codigos = self._pedir_codigos(base, "?estado=abierto")
        self.assertEqual(datos["total"], 2)
        self.assertEqual(codigos, ["INC-2026-003", "INC-2026-001"])
        datos, codigos = self._pedir_codigos(base, "?estado=cerrado")
        self.assertEqual(datos["total"], 1)
        self.assertEqual(codigos, ["INC-2026-002"])

    def test_filtro_equipo(self):
        base = self._iniciar()
        datos, codigos = self._pedir_codigos(base, "?equipo=7")
        self.assertEqual(datos["total"], 2)
        self.assertEqual(codigos, ["INC-2026-003", "INC-2026-001"])
        datos, codigos = self._pedir_codigos(base, "?equipo=8")
        self.assertEqual(datos["total"], 1)
        self.assertEqual(codigos, ["INC-2026-002"])
        datos, codigos = self._pedir_codigos(base, "?equipo=999")
        self.assertEqual(datos["total"], 0)
        self.assertEqual(codigos, [])

    def test_filtro_fechas_inclusive_en_ambos_extremos(self):
        base = self._iniciar()
        datos, codigos = self._pedir_codigos(
            base, "?desde=2026-03-10&hasta=2026-03-20"
        )
        self.assertEqual(datos["total"], 2)
        self.assertEqual(codigos, ["INC-2026-003", "INC-2026-002"])
        datos, codigos = self._pedir_codigos(base, "?desde=2026-03-10")
        self.assertEqual(codigos, ["INC-2026-003", "INC-2026-002"])
        datos, codigos = self._pedir_codigos(base, "?hasta=2026-03-10")
        self.assertEqual(codigos, ["INC-2026-002", "INC-2026-001"])

    def test_fecha_invalida_2026_02_30_da_400(self):
        base = self._iniciar()
        for parametro in ("desde", "hasta"):
            with self.subTest(parametro=parametro):
                respuesta = peticion(
                    base, f"/incidentes?{parametro}=2026-02-30"
                )
                self.assertEqual(respuesta.estado, 400)

    def test_desde_mayor_que_hasta_da_400(self):
        base = self._iniciar()
        respuesta = peticion(
            base, "/incidentes?desde=2026-03-20&hasta=2026-03-10"
        )
        self.assertEqual(respuesta.estado, 400)

    def test_q_busca_en_titulo_equipo_codigo_y_texto_de_entrada(self):
        base = self._iniciar()
        casos = [
            ("latencia", ["INC-2026-002"]),
            ("CAÍDA", ["INC-2026-001"]),
            ("acceso-sur", ["INC-2026-002"]),
            ("borde-norte", ["INC-2026-003", "INC-2026-001"]),
            ("ups", ["INC-2026-003"]),
            ("INC-2026-002", ["INC-2026-002"]),
            ("inexistente", []),
        ]
        for q, esperados in casos:
            with self.subTest(q=q):
                datos, codigos = self._pedir_codigos(
                    base, f"?q={quote(q, safe='')}"
                )
                self.assertEqual(codigos, esperados)
                self.assertEqual(datos["total"], len(esperados))

    def test_q_de_201_caracteres_da_400_y_de_200_es_valido(self):
        base = self._iniciar()
        self.assertEqual(
            peticion(base, "/incidentes?q=" + "a" * 201).estado, 400
        )
        self.assertEqual(
            peticion(base, "/incidentes?q=" + "a" * 200).estado, 200
        )

    def test_parametros_desconocidos_o_repetidos_dan_400(self):
        base = self._iniciar()
        for ruta in (
            "/incidentes?desconocido=1",
            "/incidentes?estado=abierto&estado=cerrado",
            "/incidentes?q=a&q=b",
            "/incidentes?estado=otro",
            "/incidentes?equipo=abc",
            "/incidentes?equipo=0",
        ):
            with self.subTest(ruta=ruta):
                self.assertEqual(peticion(base, ruta).estado, 400)

    def test_equipos_id_incidentes_equivale_a_filtro_equipo_y_acepta_filtros(self):
        base = self._iniciar()
        respuesta = peticion(base, "/equipos/7/incidentes")
        self.assertEqual(respuesta.estado, 200)
        datos = respuesta.json()
        self.assertEqual(datos["total"], 2)
        self.assertEqual(
            [i["codigo"] for i in datos["incidentes"]],
            ["INC-2026-003", "INC-2026-001"],
        )
        respuesta = peticion(base, "/equipos/7/incidentes?estado=cerrado")
        self.assertEqual(respuesta.json()["total"], 0)
        respuesta = peticion(base, "/equipos/7/incidentes?q=ups")
        self.assertEqual(
            [i["codigo"] for i in respuesta.json()["incidentes"]],
            ["INC-2026-003"],
        )
        respuesta = peticion(base, "/equipos/8/incidentes")
        self.assertEqual(
            [i["codigo"] for i in respuesta.json()["incidentes"]],
            ["INC-2026-002"],
        )

    def test_equipos_con_parametro_equipo_en_query_da_400(self):
        base = self._iniciar()
        self.assertEqual(
            peticion(base, "/equipos/7/incidentes?equipo=7").estado, 400
        )

    def test_elementos_del_indice_se_devuelven_tal_cual_con_claves_extra(self):
        base = self._iniciar()
        datos, _ = self._pedir_codigos(base, "?estado=abierto")
        elemento = datos["incidentes"][0]
        self.assertEqual(elemento["codigo"], "INC-2026-003")
        self.assertEqual(elemento["extra_indice"], {"marca": "conservar"})

    def test_ficha_devuelve_incidente_y_resumen_tal_cual_con_claves_extra(self):
        base = self._iniciar()
        respuesta = peticion(base, "/incidentes/INC-2026-003")
        self.assertEqual(respuesta.estado, 200)
        datos = respuesta.json()
        self.assertEqual(datos["incidente"]["extra_archivo"], 1)
        self.assertEqual(datos["incidente"]["codigo"], "INC-2026-003")
        self.assertEqual(datos["resumen"]["extra_indice"], {"marca": "conservar"})
        self.assertEqual(datos["resumen"]["codigo"], "INC-2026-003")
        self.assertEqual(
            datos["incidente"]["entradas"][0]["texto"],
            "Aviso de UPS en el nodo",
        )

    def _iniciar_con_elementos(self, elementos):
        temporal = tempfile.TemporaryDirectory()
        self.addCleanup(temporal.cleanup)
        raiz = _armar_almacen_con_elementos(Path(temporal.name), elementos)
        return self._iniciar(raiz=raiz)

    def test_listado_ordena_indice_desordenado_por_abierto_descendente(self):
        base = self._iniciar_con_elementos(
            [
                ("INC-2026-002", "2026-03-10 12:00:00"),
                ("INC-2026-004", "2026-04-01 08:00:00"),
                ("INC-2026-001", "2026-03-01 10:00:00"),
                ("INC-2026-003", "2026-05-08 09:30:00"),
            ]
        )
        datos, codigos = self._pedir_codigos(base)
        self.assertEqual(datos["total"], 4)
        self.assertEqual(
            codigos,
            ["INC-2026-003", "INC-2026-004", "INC-2026-002", "INC-2026-001"],
        )

    def test_listado_desempata_por_codigo_descendente_con_mismo_abierto(self):
        base = self._iniciar_con_elementos(
            [
                ("INC-2026-002", "2026-04-02 10:00:00"),
                ("INC-2026-005", "2026-04-02 10:00:00"),
            ]
        )
        datos, codigos = self._pedir_codigos(base)
        self.assertEqual(datos["total"], 2)
        self.assertEqual(codigos, ["INC-2026-005", "INC-2026-002"])

    def test_listado_elemento_sin_abierto_de_tipo_texto_queda_ultimo(self):
        base = self._iniciar_con_elementos(
            [
                ("INC-2026-005", "2026-03-05 10:00:00"),
                ("INC-2026-008", _SIN_ABIERTO),
                ("INC-2026-010", None),
                ("INC-2026-001", "2026-03-01 10:00:00"),
            ]
        )
        datos, codigos = self._pedir_codigos(base)
        self.assertEqual(datos["total"], 4)
        self.assertEqual(
            codigos,
            ["INC-2026-005", "INC-2026-001", "INC-2026-010", "INC-2026-008"],
        )

    def test_listado_paginacion_sobre_indice_desordenado_cubre_todo_una_vez(self):
        base = self._iniciar_con_elementos(
            [
                ("INC-2026-002", "2026-03-10 10:00:00"),
                ("INC-2026-050", "2026-05-01 10:00:00"),
                ("INC-2026-001", "2026-03-01 10:00:00"),
                ("INC-2026-040", "2026-04-01 10:00:00"),
                ("INC-2026-030", "2026-03-30 10:00:00"),
            ]
        )
        completo, codigos_completos = self._pedir_codigos(base, "?por_pagina=50")
        self.assertEqual(
            codigos_completos,
            [
                "INC-2026-050",
                "INC-2026-040",
                "INC-2026-030",
                "INC-2026-002",
                "INC-2026-001",
            ],
        )
        union = []
        for pagina in (1, 2, 3):
            datos, codigos = self._pedir_codigos(
                base, f"?por_pagina=2&pagina={pagina}"
            )
            self.assertEqual(datos["total"], completo["total"])
            union.extend(codigos)
        self.assertEqual(union, codigos_completos)
        self.assertEqual(len(union), len(set(union)))

    def test_ficha_con_archivo_sin_entrada_en_indice_devuelve_resumen_null(self):
        temporal = tempfile.TemporaryDirectory()
        self.addCleanup(temporal.cleanup)
        raiz = Path(temporal.name)
        crear_almacen(
            raiz,
            indice={},
            incidentes={"INC-2026-004": incidente_basico("INC-2026-004")},
        )
        base = self._iniciar(raiz=raiz)
        respuesta = peticion(base, "/incidentes/INC-2026-004")
        self.assertEqual(respuesta.estado, 200)
        self.assertIsNone(respuesta.json()["resumen"])
        self.assertEqual(respuesta.json()["incidente"]["codigo"], "INC-2026-004")


if __name__ == "__main__":
    unittest.main()
