# SPDX-License-Identifier: GPL-3.0-or-later
# Copyright (c) 2026 Alma Creativa
"""Simulador mínimo de la API de eventos de LibreNMS para las pruebas."""

import datetime
import re

import ayuda

TOKEN_SIMULADO = "TOKENSECRETO_0123456789"

DISPOSITIVOS = {
    "router-1": 11,
    "router-2": 12,
    "router-3": 13,
    "switch-1": 21,
}


class LibreNMSFalso:
    def __init__(self, retraso_ingesta=0, token_esperado=TOKEN_SIMULADO,
                 fallar_post=None, dispositivos=None):
        self.servidor = ayuda.ServidorFalso()
        self.url = self.servidor.url
        self.token_esperado = token_esperado
        self.dispositivos = dict(dispositivos or DISPOSITIVOS)
        self.ids_a_nombres = {str(v): k for k, v in self.dispositivos.items()}
        self.filas = []
        self.siguiente_event_id = 5000
        self.siguiente_codigo = 1
        self.anio = 2026
        self.secuencia_fecha = 0
        self.retraso_ingesta = retraso_ingesta
        self.fallar_post = dict(fallar_post or {})
        self.claves_codigos = {}
        self.claves_reveladas = set()
        self.pendientes = {}
        self.servidor.responder = self._responder

    def cerrar(self):
        self.servidor.cerrar()

    @property
    def peticiones(self):
        return self.servidor.peticiones

    # -- utilidades ---------------------------------------------------------

    def _resolver_dispositivo(self, referencia):
        referencia = str(referencia)
        if referencia in self.dispositivos:
            return self.dispositivos[referencia], referencia
        if referencia in self.ids_a_nombres:
            return int(referencia), self.ids_a_nombres[referencia]
        return None, None

    @staticmethod
    def _accion_y_clave(texto):
        cabecera = ""
        inicio = texto.find("[")
        fin = texto.find("]", inicio + 1) if inicio != -1 else -1
        if inicio != -1 and fin != -1:
            cabecera = texto[inicio + 1:fin]
        accion = cabecera.split(" ", 1)[0].lower() if cabecera else ""
        coincidencia = re.search(r"#([A-Za-z0-9_-]{6,40})", cabecera)
        clave = coincidencia.group(1) if coincidencia else None
        return accion, clave

    def _nueva_fila(self, device_id, nombre, cuerpo):
        self.siguiente_event_id += 1
        self.secuencia_fecha += 1
        fecha = (
            datetime.datetime(2026, 12, 3, 8, 0, 0)
            + datetime.timedelta(seconds=self.secuencia_fecha)
        ).strftime("%Y-%m-%d %H:%M:%S")
        fila = {
            "event_id": self.siguiente_event_id,
            "device_id": device_id,
            "host": device_id,
            "hostname": nombre,
            "sysName": nombre,
            "datetime": fecha,
            "message": cuerpo.get("text"),
            "type": cuerpo.get("type"),
            "reference": cuerpo.get("reference"),
            "username": "operador-api",
            "severity": cuerpo.get("severity", 2),
        }
        self.filas.append(fila)
        return fila

    def _revelar(self, clave):
        codigo = self.claves_codigos[clave]
        self.claves_reveladas.add(clave)
        for fila in self.pendientes.get(clave, {}).get("filas", []):
            fila["reference"] = codigo
        self.pendientes.pop(clave, None)

    def _procesar_ingesta_en_get(self):
        for clave in list(self.pendientes):
            pendiente = self.pendientes[clave]
            pendiente["lecturas"] += 1
            if pendiente["lecturas"] >= self.retraso_ingesta:
                self._revelar(clave)

    def revelar_todo(self):
        for clave in list(self.pendientes):
            self._revelar(clave)

    # -- HTTP ---------------------------------------------------------------

    def _responder(self, metodo, ruta, params, cuerpo, cabeceras):
        if self.token_esperado and cabeceras.get("x-auth-token") != self.token_esperado:
            return 401, {"status": "error", "message": "Unauthenticated."}
        if metodo == "POST":
            coincidencia = re.match(r"^/api/v0/devices/(.+)/eventlog$", ruta)
            if not coincidencia:
                return 404, {"status": "error", "message": "This API route doesn't exist."}
            return self._post_evento(coincidencia.group(1), cuerpo)
        if metodo == "GET":
            coincidencia = re.match(r"^/api/v0/logs/eventlog(?:/(.*))?$", ruta)
            if not coincidencia:
                return 404, {"status": "error", "message": "This API route doesn't exist."}
            return self._get_eventlog(coincidencia.group(1), params)
        return 405, {"status": "error", "message": "método no soportado"}

    def _post_evento(self, referencia_equipo, cuerpo):
        if not isinstance(cuerpo, dict) or "text" not in cuerpo:
            return 400, {"status": "error", "message": "No Eventlog text provided."}
        device_id, nombre = self._resolver_dispositivo(referencia_equipo)
        if device_id is None:
            return 404, {"status": "error", "message": "%s device does not exist" % referencia_equipo}
        if nombre in self.fallar_post:
            estado, mensaje = self.fallar_post[nombre]
            return estado, {"status": "error", "message": mensaje}
        fila = self._nueva_fila(device_id, nombre, cuerpo)
        texto = str(cuerpo.get("text") or "")
        referencia = cuerpo.get("reference")
        accion, clave = self._accion_y_clave(texto)
        if referencia == "NUEVO":
            if accion == "apertura" and clave:
                if clave not in self.claves_codigos:
                    self.claves_codigos[clave] = "INC-%d-%03d" % (self.anio, self.siguiente_codigo)
                    self.siguiente_codigo += 1
                codigo = self.claves_codigos[clave]
                if self.retraso_ingesta == 0 or clave in self.claves_reveladas:
                    fila["reference"] = codigo
                    self.claves_reveladas.add(clave)
                else:
                    pendiente = self.pendientes.setdefault(clave, {"filas": [], "lecturas": 0})
                    pendiente["filas"].append(fila)
            # si no es apertura con clave, queda con reference NUEVO (rechazo de ingesta real)
        return 200, {"status": "ok", "message": "Eventlog received for %s" % nombre}

    def _get_eventlog(self, referencia_equipo, params):
        if self.retraso_ingesta:
            self._procesar_ingesta_en_get()
        filas = list(self.filas)
        if referencia_equipo:
            device_id, _ = self._resolver_dispositivo(referencia_equipo)
            if device_id is None:
                return 404, {"status": "error", "message": "%s device does not exist" % referencia_equipo}
            filas = [f for f in filas if f["device_id"] == device_id]
        filas.sort(key=lambda f: (f["datetime"], f["event_id"]), reverse=True)
        total = len(filas)
        try:
            inicio = int(params.get("start") or 0)
            limite = int(params.get("limit") or 50)
        except ValueError:
            inicio, limite = 0, 50
        recorte = filas[inicio:inicio + limite]
        return 200, {"status": "ok", "logs": recorte, "count": len(recorte), "total": total}


class ServicioLecturaFalso:
    """Simulador mínimo del servicio de lectura bitacora-lectura (contrato de T-05)."""

    def __init__(self, token_esperado=TOKEN_SIMULADO, avisos=None):
        self.servidor = ayuda.ServidorFalso()
        self.url = self.servidor.url
        self.token_esperado = token_esperado
        self.avisos = list(avisos or [])
        self.indice = {}
        self.archivos = {}
        self.forzar = None
        self.servidor.responder = self._responder

    def cerrar(self):
        self.servidor.cerrar()

    @property
    def peticiones(self):
        return self.servidor.peticiones

    def agregar(self, elemento, entradas=None, extra=None):
        codigo = elemento["codigo"]
        self.indice[codigo] = dict(elemento)
        archivo = {
            "esquema": 1,
            "codigo": codigo,
            "rev": 1,
            "entradas": list(entradas or []),
            "alertas": None,
        }
        if extra:
            archivo.update(extra)
        self.archivos[codigo] = archivo
        return self.indice[codigo]

    def _ordenados(self):
        return sorted(
            self.indice.values(),
            key=lambda e: (e.get("abierto") or "", e.get("codigo") or ""),
            reverse=True,
        )

    def _get_incidentes(self, params):
        if "pagina" in params and not params["pagina"].isdigit():
            return 400, {"error": "pagina inválida"}
        try:
            pagina = int(params.get("pagina") or 1)
            por_pagina = int(params.get("por_pagina") or 50)
        except ValueError:
            return 400, {"error": "parámetros de paginación inválidos"}
        if pagina < 1 or not (1 <= por_pagina <= 200):
            return 400, {"error": "parámetros de paginación inválidos"}
        elementos = self._ordenados()
        estado = params.get("estado")
        if estado is not None:
            if estado not in ("abierto", "cerrado"):
                return 400, {"error": "estado inválido"}
            elementos = [e for e in elementos if e.get("estado") == estado]
        inicio = (pagina - 1) * por_pagina
        recorte = elementos[inicio:inicio + por_pagina]
        return 200, {
            "total": len(elementos),
            "pagina": pagina,
            "por_pagina": por_pagina,
            "incidentes": recorte,
            "avisos": list(self.avisos),
        }

    def _responder(self, metodo, ruta, params, cuerpo, cabeceras):
        if self.forzar is not None:
            forzada = self.forzar(metodo, ruta, params, cabeceras)
            if forzada is not None:
                return forzada
        if self.token_esperado and cabeceras.get("x-auth-token") != self.token_esperado:
            return 401, {"error": "Token inválido"}
        if metodo != "GET":
            return 405, {"error": "método no permitido"}
        if ruta == "/incidentes":
            return self._get_incidentes(params)
        if ruta.startswith("/incidentes/"):
            codigo = ruta[len("/incidentes/"):]
            if codigo not in self.archivos:
                return 404, {"error": "No se encontró %s en el almacén" % codigo}
            return 200, {
                "incidente": self.archivos[codigo],
                "resumen": self.indice.get(codigo),
            }
        return 404, {"error": "ruta desconocida"}
