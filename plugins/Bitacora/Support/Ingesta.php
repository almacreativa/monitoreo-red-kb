<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

namespace App\Plugins\Bitacora\Support;

/** Ingesta idempotente de filas del eventlog (type = incidencia) hacia el almacén. */
class Ingesta
{
    /** Por qué no se tomó una fila, en palabras. */
    public const MOTIVOS = [
        'ack_codigo' => 'El Ack nombra un incidente que no existe', 'malformada' => 'Fila mal formada', 'event_id' => 'Fila sin identificador', 'equipo' => 'Sin equipo', 'fecha' => 'Fecha inválida',
        'mensaje' => 'Mensaje vacío o con una acción desconocida', 'usuario' => 'El usuario no puede registrar', 'codigo' => 'Código inválido',
        'nuevo_sin_apertura' => 'Nota o cierre sin código', 'inexistente' => 'El incidente no existe', 'error_almacen' => 'Error del almacén',
    ];

    private Almacen $a;

    public function __construct(Almacen $a)
    {
        $this->a = $a;
    }

    /**
     * @param array $filas filas con event_id, device_id, datetime, message, reference, username
     * @return array{nuevas:int,unidas:int,rechazadas:array,asignaciones:array,codigos:array}
     */
    public function procesar(array $filas, callable $nombreEquipo, callable $autorizado, string $origen = 'api', bool $laxo = false): array
    {
        return $this->a->conBloqueo(function () use ($filas, $nombreEquipo, $autorizado, $origen, $laxo): array {
            $res = ['nuevas' => 0, 'unidas' => 0, 'rechazadas' => [], 'asignaciones' => [], 'codigos' => []];
            $conocidos = [];   // código => [event_id => true], se carga solo lo que las filas mencionan
            $enLote = [];
            $tocados = [];

            $orden = [];
            foreach (array_values($filas) as $i => $fila) {
                $ev = null;
                if (is_array($fila)) {
                    $raw = $fila['event_id'] ?? null;
                    if (is_int($raw) || (is_string($raw) && ctype_digit($raw))) {
                        $ev = (int) $raw;
                    }
                }
                $orden[] = ['ev' => $ev ?? PHP_INT_MAX, 'i' => $i, 'f' => $fila];
            }
            usort($orden, static fn (array $x, array $y): int => ($x['ev'] <=> $y['ev']) ?: ($x['i'] <=> $y['i']));

            foreach ($orden as $item) {
                try {
                    $this->procesarFila($item['f'], $nombreEquipo, $autorizado, $origen, $laxo, $conocidos, $enLote, $res, $tocados);
                } catch (\Throwable $e) {
                    $res['rechazadas'][] = $this->rechazo($item['f'], 'error_almacen', $e->getMessage());
                }
            }
            $res['codigos'] = array_values(array_unique($tocados));

            return $res;
        });
    }

    private function procesarFila(
        mixed $fila,
        callable $nombreEquipo,
        callable $autorizado,
        string $origen,
        bool $laxo,
        array &$conocidos,
        array &$enLote,
        array &$res,
        array &$tocados
    ): void {
        if (! is_array($fila)) {
            $res['rechazadas'][] = $this->rechazo($fila, 'malformada');

            return;
        }
        $evRaw = $fila['event_id'] ?? null;
        if (! (is_int($evRaw) || (is_string($evRaw) && ctype_digit($evRaw))) || (int) $evRaw <= 0) {
            $res['rechazadas'][] = $this->rechazo($fila, 'event_id');

            return;
        }
        $eventId = (int) $evRaw;
        $claveEv = (string) $eventId;
        $refFila = strtoupper(trim(is_scalar($fila['reference'] ?? null) ? (string) $fila['reference'] : ''));
        if (preg_match(Modelo::CODE_RE, $refFila)) {
            $conocidos[$refFila] ??= $this->eventosDe($refFila);
        }
        if (isset($conocidos[$refFila][$eventId]) || isset($enLote[$claveEv])) {
            return;
        }
        $enLote[$claveEv] = true;

        $devRaw = $fila['device_id'] ?? null;
        if (! (is_int($devRaw) || (is_string($devRaw) && ctype_digit($devRaw))) || (int) $devRaw <= 0) {
            $res['rechazadas'][] = $this->rechazo($fila, 'equipo');

            return;
        }
        $deviceId = (int) $devRaw;
        try {
            $nombreRaw = $nombreEquipo($deviceId);
        } catch (\Throwable) {
            $nombreRaw = null;
        }
        $nombre = is_string($nombreRaw) ? trim($nombreRaw) : (is_scalar($nombreRaw) ? trim((string) $nombreRaw) : '');
        if ($nombre === '') {
            $res['rechazadas'][] = $this->rechazo($fila, 'equipo');

            return;
        }

        $fechaRaw = $fila['datetime'] ?? null;
        if (! is_string($fechaRaw)) {
            $res['rechazadas'][] = $this->rechazo($fila, 'fecha');

            return;
        }
        $fecha = trim($fechaRaw);
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $fecha);
        if ($dt === false || $dt->format('Y-m-d H:i:s') !== $fecha) {
            $res['rechazadas'][] = $this->rechazo($fila, 'fecha');

            return;
        }
        $anio = (int) $dt->format('Y');

        $msgRaw = $fila['message'] ?? null;
        if (! is_string($msgRaw)) {
            $res['rechazadas'][] = $this->rechazo($fila, 'mensaje');

            return;
        }
        $interp = Modelo::interpretar($msgRaw);
        if ($interp === null) {
            $res['rechazadas'][] = $this->rechazo($fila, 'mensaje');

            return;
        }
        $texto = Modelo::limpiarTexto($interp['texto']);
        if ($texto === '') {
            $res['rechazadas'][] = $this->rechazo($fila, 'mensaje');

            return;
        }
        $accion = $interp['accion'];
        $causa = $interp['causa'];

        $userRaw = $fila['username'] ?? null;
        if ($userRaw !== null && ! is_scalar($userRaw)) {
            $res['rechazadas'][] = $this->rechazo($fila, 'usuario');

            return;
        }
        $usuario = $userRaw === null ? null : (string) $userRaw;
        try {
            $ok = (bool) $autorizado($usuario);
        } catch (\Throwable) {
            $ok = false;
        }
        if (! $ok) {
            $res['rechazadas'][] = $this->rechazo($fila, 'usuario');

            return;
        }
        $usuarioGuardar = $usuario ?? '';

        $refRaw = $fila['reference'] ?? '';
        if ($refRaw !== null && ! is_scalar($refRaw)) {
            $res['rechazadas'][] = $this->rechazo($fila, 'codigo');

            return;
        }
        $ref = $refRaw === null ? '' : strtoupper(trim((string) $refRaw));
        $clave = $interp['clave'];
        if ($clave !== null && $this->claveConOtroTexto($ref, $clave, $accion, $interp['causa'], $texto)) {
            // reutilizaron la clave para otra cosa: es una entrada distinta, no un reintento (derivada: reprocesar da lo mismo)
            $clave = substr(sha1($clave . "\0" . $interp['causa'] . "\0" . $texto), 0, 16);
        }
        $claveInterna = $clave ?? sha1($fecha . $msgRaw . $usuarioGuardar);
        $borrados = $this->a->estado()['borrados'];
        $asignado = false;
        $codigo = null;

        if ($ref === '' || $ref === 'NUEVO') {
            if ($accion !== 'apertura') {
                $res['rechazadas'][] = $this->rechazo($fila, 'nuevo_sin_apertura');

                return;
            }
            $asignado = true;
            $codigo = $this->a->codigoDeClave($claveInterna);
            if ($codigo !== null) {
                if (in_array($codigo, $borrados, true)) {
                    return;
                }
                if (! preg_match(Modelo::CODE_RE, $codigo)) {
                    $codigo = null;
                }
            }
            if ($codigo === null) {
                $codigo = $this->a->reservarCodigo($anio);
                $this->a->registrarClave($claveInterna, $codigo);
            }
        } else {
            $codigo = $ref;
            if (! preg_match(Modelo::CODE_RE, $codigo)) {
                $res['rechazadas'][] = $this->rechazo($fila, 'codigo');

                return;
            }
            if (in_array($codigo, $borrados, true)) {
                return;
            }
            if (! $this->a->codigoAceptable($codigo)) {
                $res['rechazadas'][] = $this->rechazo($fila, 'codigo');

                return;
            }
            if ($accion !== 'apertura' && ! $laxo && $this->a->leer($codigo) === null) {
                $res['rechazadas'][] = $this->rechazo($fila, 'inexistente');

                return;
            }
        }

        $entrada = [
            'fecha' => $fecha,
            'accion' => $accion,
            'causa' => $accion === 'cierre' ? ($causa ?? 'Sin clasificar') : null,
            'texto' => $texto,
            'usuario' => $usuarioGuardar,
            'origen' => $origen,
            'clave' => $clave,
            'equipos' => [['id' => $deviceId, 'nombre' => $nombre]],
            'eventos' => [$eventId],
        ];
        if ($clave === null) {
            // copia en el eventlog de una entrada del formulario: es la misma aunque allí no figure la clave
            foreach ($this->a->leer($codigo)['entradas'] ?? [] as $e) {
                if ([$e['fecha'], $e['accion'], $e['causa'], $e['texto'], $e['usuario']] === [$fecha, $accion, $entrada['causa'], $texto, $usuarioGuardar]) {
                    $entrada['clave'] = $e['clave'];
                    break;
                }
            }
        }
        $entrada['id'] = Modelo::idEntrada($codigo, $entrada);

        $r = $this->a->agregar($codigo, $entrada);
        if ($r['nueva']) {
            $res['nuevas']++;
        } elseif ($r['cambio']) {
            $res['unidas']++;
        }
        if ($asignado) {
            $res['asignaciones'][$eventId] = $codigo;
        }
        if ($r['cambio']) {
            $tocados[] = $codigo;
        }
        if ($asignado || $clave !== null) {
            $this->a->registrarClave($claveInterna, $codigo);
        }
    }

    private function claveConOtroTexto(string $ref, string $clave, string $accion, ?string $causa, string $texto): bool
    {
        $codigo = preg_match(Modelo::CODE_RE, $ref) ? $ref : $this->a->codigoDeClave($clave);
        foreach ($codigo === null ? [] : ($this->a->leer($codigo)['entradas'] ?? []) as $e) {
            if ($e['clave'] === $clave && $e['accion'] === $accion) {
                return $e['texto'] !== $texto || $e['causa'] !== $causa;
            }
        }

        return false;
    }

    /** @return array<int,true> event_id ya guardados en ese incidente */
    private function eventosDe(string $codigo): array
    {
        $ids = [];
        foreach ($this->a->leer($codigo)['entradas'] ?? [] as $e) {
            foreach ($e['eventos'] ?? [] as $ev) {
                $ids[(int) $ev] = true;
            }
        }

        return $ids;
    }

    private function rechazo(mixed $fila, string $motivo, ?string $detalle = null): array
    {
        $f = is_array($fila) ? $fila : [];
        $ev = $f['event_id'] ?? null;
        $out = [
            'event_id' => is_scalar($ev) ? $ev : null,
            'motivo' => $motivo,
            'fecha' => is_scalar($f['datetime'] ?? null) ? (string) $f['datetime'] : null,
            'mensaje' => is_scalar($f['message'] ?? null) ? (string) $f['message'] : null,
            'usuario' => is_scalar($f['username'] ?? null) ? (string) $f['username'] : null,
        ];
        if ($detalle !== null) {
            $out['detalle'] = $detalle;
        }

        return $out;
    }
}
