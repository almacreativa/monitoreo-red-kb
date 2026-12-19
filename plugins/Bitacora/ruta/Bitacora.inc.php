<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

// Punto de entrada de plugin/v1/Bitacora (se monta como html/plugins/Bitacora/Bitacora.inc.php).
// LibreNMS lo incluye desde PluginLegacyController, con sesión y CSRF ya verificados.
// Si nginx lo ejecuta directo, sin Laravel, no hace nada.

use App\Plugins\Bitacora\Support\Registro;
use Illuminate\Http\Exceptions\HttpResponseException;

if (! function_exists('app') || ! class_exists(Registro::class)) {
    exit;
}

$respuesta = request()->isMethod('post') ? Registro::procesar() : redirect(url('plugin/Bitacora'));

// el controlador abrió un buffer y cambió de directorio: se deja todo como estaba antes de responder
ob_end_clean();
chdir(base_path());
throw new HttpResponseException($respuesta);
