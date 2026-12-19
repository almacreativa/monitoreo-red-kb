<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

namespace App\Plugins\Bitacora\Support;

use Symfony\Component\HttpFoundation\Response;

/** CSV de los incidentes del período: GET plugin/v1/Bitacora?csv=1&desde=&hasta= */
class Descarga
{
    public static function csv(): Response
    {
        if (! auth()->user()?->can('global-read')) {
            return response('No tenés permiso para ver la Bitácora.', 403)->header('Content-Type', 'text/plain; charset=UTF-8');
        }
        [$desde, $hasta, $error] = Reportes::rango(request('desde'), request('hasta'));
        if ($error !== null) {
            return response($error, 422)->header('Content-Type', 'text/plain; charset=UTF-8');
        }
        try {
            $csv = Reportes::csv(Incidents::almacen()->indice(), $desde, $hasta);
        } catch (\Throwable) {
            return response('No se pudo leer el almacén de la Bitácora.', 503)->header('Content-Type', 'text/plain; charset=UTF-8');
        }
        $nombre = 'bitacora' . ($desde ? "-desde-{$desde}" : '') . ($hasta ? "-hasta-{$hasta}" : '') . '.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$nombre}\"",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
