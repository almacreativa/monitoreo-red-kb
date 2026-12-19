<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

namespace App\Plugins\Bitacora\Support;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Eventlog;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\Severity;

/**
 * Registro de entradas desde el formulario (POST plugin/v1/Bitacora).
 */
class Registro
{
    /** Procesa el POST y devuelve la redirección con su mensaje. Nunca lanza. */
    public static function procesar(): RedirectResponse
    {
        $old = self::entradaVieja();
        // ante un error en una nota o un cierre se vuelve al mismo incidente, con lo escrito
        $codigo = strtoupper(trim($old['codigo']));
        $volver = $old['accion'] !== 'apertura' && preg_match(Modelo::CODE_RE, $codigo) ? $codigo : null;
        try {
            $user = auth()->user();
            if (! $user || ! $user->can('plugin.admin')) {
                return self::ir(null, ['bitacora_errors' => ['No tenés permiso para registrar en la Bitácora.']]);
            }
            $r = self::ejecutar($user);
            if (! empty($r['errores'])) {
                return self::ir($volver, ['bitacora_errors' => $r['errores'], 'bitacora_old' => $old]);
            }

            return self::ir($r['codigo'], [
                'bitacora_ok' => $r['duplicado'] ? "Sin cambios: ya estaba registrado en {$r['codigo']}." : "Registrado en {$r['codigo']}.",
                'bitacora_aviso' => $r['aviso'] ?? null,
            ]);
        } catch (\Throwable $e) {
            Log::error('Bitácora: error al registrar: ' . $e->getMessage(), ['exception' => $e]);
            $msg = $e instanceof AlmacenException
                ? 'No se pudo guardar en el almacén de la Bitácora. Avisá al administrador: el detalle está en el log de LibreNMS.'
                : 'No se pudo registrar por un error interno. El detalle está en el log de LibreNMS.';

            return self::ir($volver, ['bitacora_errors' => [$msg], 'bitacora_old' => $old]);
        }
    }

    private static function ir(?string $codigo, array $flash): RedirectResponse
    {
        return redirect(url('plugin/Bitacora') . ($codigo ? "?ver={$codigo}" : ''))->with($flash);
    }

    private static function ejecutar($user): array
    {
        $p = request()->all();
        $accion = trim(self::texto($p, 'accion'));
        if (! isset(Modelo::ACCIONES[$accion])) {
            return ['errores' => ['Acción inválida: no se registró nada']];
        }

        $errores = [];

        $texto = Modelo::limpiarTexto(self::texto($p, 'texto'));
        if ($texto === '') {
            $errores[] = 'Falta la descripción.';
        } elseif (mb_strlen($texto) > Modelo::MAX_TEXTO) {
            $errores[] = 'La descripción tiene más de ' . Modelo::MAX_TEXTO . ' caracteres: acortala (no se recorta automáticamente).';
        }

        $codigo = strtoupper(trim(self::texto($p, 'codigo')));
        if ($codigo !== '' && ! preg_match(Modelo::CODE_RE, $codigo)) {
            $errores[] = "El código «{$codigo}» no tiene el formato INC-AAAA-NNN.";
        }
        if ($codigo === '' && $accion !== 'apertura') {
            $errores[] = 'Para una nota o un cierre indicá el código del incidente (o usá el botón «Agregar nota» del incidente).';
        }

        $claveRaw = trim(self::texto($p, 'clave'));
        $clave = $claveRaw === '' ? null : $claveRaw;
        if ($clave !== null && ! preg_match('/^[A-Za-z0-9_-]{6,40}$/', $clave)) {
            $errores[] = 'El envío no es válido (clave): recargá la página e intentá de nuevo.';
        }

        $causaKey = self::texto($p, 'causa');
        $causa = null;
        if ($accion === 'cierre') {
            if ($causaKey === '') {
                $errores[] = 'Elegí la causa del cierre.';
            } elseif (! isset(Modelo::CAUSAS[$causaKey])) {
                $errores[] = 'La causa del cierre no es válida.';
            } else {
                $causa = Modelo::CAUSAS[$causaKey];
            }
        } elseif ($causaKey !== '' && ! isset(Modelo::CAUSAS[$causaKey])) {
            $errores[] = 'La causa indicada no es válida.';
        }

        $inicio = self::texto($p, 'inicio');
        $fechaValida = true;
        try {
            $fecha = $inicio === '' ? Carbon::now() : Carbon::parse($inicio);
        } catch (\Throwable) {
            $fechaValida = false;
            $fecha = Carbon::now();
            $errores[] = 'La fecha de «Cuándo ocurrió» no es válida.';
        }
        if ($fechaValida && $inicio !== '') {
            if ($fecha->gt(Carbon::now()->addSeconds(60))) {
                $errores[] = 'La fecha de «Cuándo ocurrió» no puede ser futura.';
            }
            if ($fecha->lt(Carbon::create(2000, 1, 1, 0, 0, 0))) {
                $errores[] = 'La fecha de «Cuándo ocurrió» debe ser del año 2000 o posterior.';
            }
        }
        $fechaStr = $fecha->format('Y-m-d H:i:s');

        $seleccion = [];
        foreach ((array) ($p['equipos'] ?? []) as $v) {
            if (is_scalar($v) && ctype_digit((string) $v) && (int) $v > 0) {
                $seleccion[] = (int) $v;
            }
        }
        $seleccion = array_values(array_unique($seleccion));
        $grupoRaw = self::texto($p, 'grupo');
        $grupo = ctype_digit($grupoRaw) && (int) $grupoRaw > 0 ? (int) $grupoRaw : null;

        if ($errores !== []) {
            return ['errores' => $errores];
        }

        $almacen = Incidents::almacen();
        $resultado = $almacen->conBloqueo(function () use (
            $almacen, $user, $accion, $texto, $codigo, $causa, $clave, $fecha, $fechaStr, $seleccion, $grupo
        ): array {
            $previa = $clave !== null ? $almacen->codigoDeClave($clave) : null;
            if ($previa !== null && ! self::mismoEnvio($almacen->leer($previa), $clave, $accion, $texto)) {
                // volvió atrás en el navegador y escribió otra cosa: es una entrada nueva, no un doble envío
                $previa = null;
                $clave = bin2hex(random_bytes(8));
            }
            if ($codigo === '' && $previa !== null) {
                $codigo = $previa;
            }

            $incidente = null;
            if ($codigo !== '') {
                $incidente = $almacen->leer($codigo);
                if ($accion === 'apertura') {
                    if ($incidente === null && ! $almacen->codigoAceptable($codigo)) {
                        return ['errores' => ["El código «{$codigo}» no es válido o no corresponde a un incidente conocido."]];
                    }
                } elseif ($incidente === null) {
                    return ['errores' => ["No existe el incidente {$codigo}: para empezar uno nuevo elegí «Apertura»."]];
                }
            }

            if ($accion === 'cierre' && is_array($incidente)) {
                $abierto = Modelo::derivar($incidente)['abierto'] ?? null;
                if ($abierto !== null && $fecha->lt(Carbon::parse($abierto))) {
                    return ['errores' => ['El cierre no puede ser anterior a la apertura del incidente.']];
                }
            }
            if ($accion === 'apertura' && is_array($incidente) && $previa === null) {
                $cerrado = Modelo::derivar($incidente)['cerrado'] ?? null;
                if ($cerrado !== null && $fecha->lt(Carbon::parse($cerrado))) {
                    return ['errores' => ["La reapertura no puede ser anterior al último cierre ({$cerrado})."]];
                }
            }

            $ids = collect($seleccion);
            if ($grupo !== null) {
                $grupoModelo = DeviceGroup::find($grupo);
                if ($grupoModelo) {
                    $ids = $ids->merge($grupoModelo->devices()->pluck('devices.device_id'));
                }
            }
            if ($ids->isEmpty() && $accion !== 'apertura' && is_array($incidente)) {
                $derivado = Modelo::derivar($incidente);
                $ids = collect(array_map(
                    fn ($eq) => (int) $eq['id'],
                    Incidents::equiposDerivados($derivado['equipos'] ?? []),
                ));
            }
            $ids = $ids->map(fn ($v) => (int) $v)->filter(fn ($v) => $v > 0)->unique()->values();
            $equipos = $ids->isEmpty()
                ? collect()
                : Device::hasAccess($user)->whereIn('device_id', $ids)->orderBy('device_id')
                    ->get(['device_id', 'display', 'hostname']);
            if ($equipos->isEmpty()) {
                return ['errores' => ['Elegí al menos un equipo o un grupo.']];
            }

            if ($codigo === '') {
                $codigo = $almacen->reservarCodigo((int) $fecha->format('Y'));
            }

            $entrada = [
                'fecha' => $fechaStr,
                'accion' => $accion,
                'causa' => $accion === 'cierre' ? $causa : null,
                'texto' => $texto,
                'usuario' => (string) ($user->username ?? ''),
                'origen' => 'web',
                'clave' => $clave,
                'equipos' => $equipos->map(fn ($d) => [
                    'id' => (int) $d->device_id,
                    'nombre' => $d->displayName() ?: '#' . $d->device_id,
                ])->values()->all(),
                'eventos' => [],
                'registrada' => Carbon::now()->format('Y-m-d H:i:s'),
            ];
            $entrada['id'] = Modelo::idEntrada($codigo, $entrada);

            $res = $almacen->agregar($codigo, $entrada);
            $idEntrada = (string) ($res['entrada']['id'] ?? $entrada['id']);
            $nueva = (bool) ($res['nueva'] ?? true);
            if ($clave !== null) {
                $almacen->registrarClave($clave, $codigo);
            }
            if (! $nueva) {
                return ['codigo' => $codigo, 'duplicado' => true];
            }

            $eventIds = [];
            $espejoOk = false;
            try {
                $eventIds = DB::transaction(function () use ($equipos, $fecha, $accion, $entrada, $texto, $codigo, $user): array {
                    $ids = [];
                    $severidad = ['apertura' => Severity::Warning, 'nota' => Severity::Info, 'cierre' => Severity::Ok][$accion]
                        ?? Severity::Info;
                    $mensaje = Modelo::mensaje($accion, $entrada['causa'], $texto);
                    $username = (string) ($user->username ?? '');
                    foreach ($equipos as $device) {
                        $evento = Eventlog::create([
                            'device_id' => (int) $device->device_id,
                            'datetime' => $fecha->copy(),
                            'message' => $mensaje,
                            'type' => Modelo::TYPE,
                            'reference' => $codigo,
                            'severity' => $severidad,
                            'username' => $username,
                        ]);
                        $ids[] = (int) $evento->event_id;
                    }

                    return $ids;
                });
                $espejoOk = true;
            } catch (\Throwable $e) {
                Log::error("Bitácora: falló el espejo en eventlog de {$codigo}: " . $e->getMessage());
            }

            $aviso = null;
            if ($espejoOk) {
                if ($eventIds !== []) {
                    try {
                        $almacen->adjuntarEventos($codigo, $idEntrada, $eventIds);
                    } catch (\Throwable $e) {
                        Log::error("Bitácora: no se pudieron adjuntar event_ids a {$codigo}: " . $e->getMessage());
                    }
                }
            } else {
                $aviso = "La entrada quedó guardada en {$codigo}, pero no se pudo copiar al eventlog.";
            }

            return ['codigo' => $codigo, 'duplicado' => false, 'aviso' => $aviso];
        });

        return is_array($resultado) ? $resultado : ['errores' => ['No se pudo registrar: el almacén está ocupado. Reintentá en unos segundos.']];
    }

    private static function mismoEnvio(?array $incidente, string $clave, string $accion, string $texto): bool
    {
        foreach ($incidente['entradas'] ?? [] as $e) {
            if (($e['clave'] ?? null) === $clave && $e['accion'] === $accion) {
                return $e['texto'] === $texto;
            }
        }

        return false;
    }

    private static function texto(array $p, string $clave): string
    {
        $v = $p[$clave] ?? '';

        return is_scalar($v) ? (string) $v : '';
    }

    private static function entradaVieja(): array
    {
        $p = request()->all();
        $equipos = [];
        foreach ((array) ($p['equipos'] ?? []) as $v) {
            if (is_scalar($v)) {
                $equipos[] = (string) $v;
            }
        }

        return [
            'accion' => self::texto($p, 'accion'),
            'codigo' => self::texto($p, 'codigo'),
            'equipos' => $equipos,
            'grupo' => self::texto($p, 'grupo'),
            'inicio' => self::texto($p, 'inicio'),
            'causa' => self::texto($p, 'causa'),
            'texto' => self::texto($p, 'texto'),
            'clave' => self::texto($p, 'clave'),
        ];
    }
}
