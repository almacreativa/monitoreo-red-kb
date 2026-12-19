<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

namespace App\Plugins\Bitacora;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Plugins\Bitacora\Support\Incidents;
use App\Plugins\Bitacora\Support\Permisos;
use App\Plugins\Bitacora\Support\Reportes;
use App\Plugins\Hooks\PageHook;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

// Página "Bitácora": incidentes paginados, ficha única (?ver=) y formulario de registro.
class Page extends PageHook
{
    public function authorize(\Illuminate\Contracts\Auth\Authenticatable $user): bool
    {
        return $user->can('global-read');
    }

    public function data(): array
    {
        if (request('vista') === 'reportes') {
            return self::reportes();
        }
        $user = auth()->user();
        $canWrite = Permisos::registrar($user);

        $old = session('bitacora_old', []);
        if (! is_array($old)) {
            $old = [];
        }
        $messages = session('bitacora_errors', []);
        if (! is_array($messages)) {
            $messages = $messages ? [$messages] : [];
        }
        $ok = session('bitacora_ok');
        $avisoRegistro = session('bitacora_aviso');

        $filter = (string) request('estado', 'abierto');
        if (! in_array($filter, ['abierto', 'cerrado', 'todos'], true)) {
            $filter = 'abierto';
        }
        $pagina = max(1, (int) request('pagina', 1));
        $ver = strtoupper(trim((string) request('ver', '')));
        if ($ver !== '' && ! preg_match(Incidents::CODE_RE, $ver)) {
            $ver = '';
        }
        $ver = $ver !== '' ? $ver : null;
        $preset = $ver ?? strtoupper(trim((string) request('code', '')));
        if ($preset === '') {
            $preset = null;
        }

        $data = [
            'title' => 'Bitácora de incidencias',
            'messages' => $messages,
            'ok' => $ok,
            'aviso' => null,
            'rechazos' => [],
            'avisoRegistro' => $avisoRegistro,
            'old' => $old,
            'filter' => $filter,
            'incidentList' => [],
            'incidents' => [],
            'counts' => ['abierto' => 0, 'cerrado' => 0, 'todos' => 0],
            'pagina' => $pagina,
            'paginas' => 1,
            'total' => 0,
            'ver' => $ver,
            'unico' => null,
            'preset' => $preset,
            'presetIncident' => null,
            'canWrite' => $canWrite,
            'nextCode' => '',
            'actions' => Incidents::ACTIONS,
            'causes' => Incidents::CAUSES,
            'groups' => [],
            'deviceIndex' => [],
            'clave' => (string) ($old['clave'] ?? '') ?: bin2hex(random_bytes(8)),
        ];

        try {
            Incidents::sincronizar(false);
        } catch (\Throwable $e) {
            $data['aviso'] = 'No se pudo sincronizar la Bitácora con el eventlog; se muestra la lista guardada.';
            try {
                Log::warning('Bitácora: sincronización falló: ' . $e->getMessage());
            } catch (\Throwable) {
            }
        }

        try {
            $almacen = Incidents::almacen();
            $indice = $almacen->indice();
            foreach ($indice as $clave => $item) {
                $c = (string) ($item['codigo'] ?? $clave);
                $data['incidentList'][] = [
                    'code' => $c,
                    'status' => (string) ($item['estado'] ?? 'abierto'),
                    'title' => Str::limit((string) ($item['titulo'] ?? ''), 70),
                ];
            }

            if ($canWrite) {
                try {
                    $data['nextCode'] = $almacen->proximoCodigo((int) date('Y'));
                } catch (\Throwable) {
                    $data['nextCode'] = '';
                }
                $corruptos = $almacen->corruptos();
                $limite = now()->subDays(30)->format('Y-m-d H:i:s');
                $rechazos = array_filter($almacen->estado()['rechazados'], fn ($r) => ($r['fecha'] ?? '') >= $limite);
                $data['rechazos'] = array_slice(array_reverse($rechazos), 0, 20);
                if (count($corruptos) || count($rechazos)) {
                    $partes = [];
                    if (count($corruptos)) {
                        $partes[] = count($corruptos) . ' archivo(s) corrupto(s)';
                    }
                    if (count($rechazos)) {
                        $partes[] = count($rechazos) . ' entrada(s) del eventlog que no se pudieron tomar (últimos 30 días)';
                    }
                    $data['aviso'] = 'Almacén de la Bitácora: ' . implode(' y ', $partes) . '.';
                }
            }

            if ($ver !== null) {
                $unico = Incidents::ver($ver);
                $data['unico'] = $unico;
                if ($unico !== null) {
                    $data['incidents'] = [$unico];
                    $data['total'] = 1;
                    $data['pagina'] = 1;
                    $data['paginas'] = 1;
                    $data['presetIncident'] = [
                        'code' => $unico['code'],
                        'status' => $unico['status'],
                        'title' => $unico['title'],
                    ];
                }
            } else {
                $lista = Incidents::lista($filter, $pagina, 20);
                $data['incidents'] = $lista['incidentes'];
                $data['counts'] = $lista['counts'];
                $data['pagina'] = $lista['pagina'];
                $data['paginas'] = $lista['paginas'];
                $data['total'] = $lista['total'];
                if ($preset !== null) {
                    foreach ($indice as $clave => $item) {
                        if ((string) ($item['codigo'] ?? $clave) === $preset) {
                            $data['presetIncident'] = [
                                'code' => $preset,
                                'status' => (string) ($item['estado'] ?? 'abierto'),
                                'title' => (string) ($item['titulo'] ?? ''),
                            ];
                            break;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            $data['aviso'] = 'No se pudo acceder al almacén de la Bitácora; la lista se muestra vacía.';
            $data['incidents'] = [];
            $data['incidentList'] = [];
            $data['unico'] = null;
            $data['presetIncident'] = null;
            $data['total'] = 0;
            $data['pagina'] = 1;
            $data['paginas'] = 1;
            $data['nextCode'] = '';
            try {
                Log::warning('Bitácora: lectura del almacén falló: ' . $e->getMessage());
            } catch (\Throwable) {
            }
        }

        if ($canWrite) {
            try {
                $data['groups'] = DeviceGroup::orderBy('name')->get(['id', 'name']);
            } catch (\Throwable) {
                $data['groups'] = [];
            }
            try {
                $data['deviceIndex'] = self::deviceIndex();
            } catch (\Throwable) {
                $data['deviceIndex'] = [];
            }
        }

        return $data;
    }

    /** Pantalla de reportes (?vista=reportes&desde=&hasta=). */
    private static function reportes(): array
    {
        [$desde, $hasta, $error] = Reportes::rango(request('desde'), request('hasta'));
        $mes = now()->startOfMonth();
        $data = [
            'content_view' => 'Bitacora::resources.views.reportes',
            'title' => 'Reportes de la Bitácora',
            'desde' => $desde, 'hasta' => $hasta, 'error' => $error, 'aviso' => null, 'r' => null,
            'atajos' => [
                'Este mes' => ['desde' => $mes->format('Y-m-d')],
                'Mes pasado' => ['desde' => $mes->copy()->subMonth()->format('Y-m-d'), 'hasta' => $mes->copy()->subDay()->format('Y-m-d')],
                'Este año' => ['desde' => $mes->format('Y-01-01')],
                'Todo' => [],
            ],
        ];
        if ($error === null) {
            try {
                Incidents::sincronizar(false);
            } catch (\Throwable) {
                $data['aviso'] = 'No se pudo sincronizar con el eventlog; el reporte usa lo ya guardado.';
            }
            try {
                $almacen = Incidents::almacen();
                $data['r'] = Reportes::calcular($almacen->indice(), $desde, $hasta);
                if (count($almacen->corruptos())) {
                    $data['aviso'] = 'Hay archivos de incidentes dañados: este reporte no los incluye (' . implode(', ', $almacen->corruptos()) . ').';
                }
            } catch (\Throwable $e) {
                $data['aviso'] = 'No se pudo leer el almacén de la Bitácora.';
                Log::warning('Bitácora: reporte falló: ' . $e->getMessage());
            }
        }

        return $data;
    }

    /**
     * Índice compacto para el buscador del formulario (se filtra en el navegador, de a 30 resultados).
     * Incluye nombre visible (nomenclatura), hostname, sysName, IP y ubicación. Respeta permisos.
     */
    private static function deviceIndex(): array
    {
        return Device::hasAccess(auth()->user())->with('location')->orderBy('display')->orderBy('hostname')
            ->get(['device_id', 'hostname', 'sysName', 'display', 'ip', 'location_id'])
            ->map(function (Device $d) {
                $name = $d->displayName();
                $text = $name . ($name !== $d->hostname ? " ({$d->hostname})" : '') . ($d->location ? ' · ' . $d->location->location : '');

                return ['id' => $d->device_id, 'text' => $text,
                    's' => mb_strtolower(implode(' ', [$text, $d->sysName, $d->ip]))];
            })->values()->all();
    }
}
