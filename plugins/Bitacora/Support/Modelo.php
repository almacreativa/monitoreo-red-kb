<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

namespace App\Plugins\Bitacora\Support;

/** Modelo puro de la Bitácora: mensajes, texto, identidad de entradas y derivación. */
class Modelo
{
    public const TYPE = 'incidencia';

    public const ACCIONES = ['apertura' => 'APERTURA', 'nota' => 'NOTA', 'cierre' => 'CIERRE'];

    public const CAUSAS = [
        'energia' => 'Energía',
        'fibra' => 'Fibra / enlace',
        'radio' => 'Radioenlace',
        'configuracion' => 'Configuración',
        'hardware' => 'Hardware',
        'proveedor' => 'Proveedor upstream',
        'mantenimiento' => 'Mantenimiento',
        'otro' => 'Otro',
    ];

    public const CODE_RE = '/^INC-\d{4}-\d{3,5}$/';

    public const MAX_TEXTO = 500;          // lo que acepta el formulario

    public static function mensaje(string $accion, ?string $causa, string $texto, ?string $clave = null): string
    {
        $etiqueta = self::ACCIONES[$accion] ?? strtoupper($accion);
        if ($accion === 'cierre') {
            $etiqueta .= ' · causa: ' . (($causa !== null && $causa !== '') ? $causa : 'Sin clasificar');
        }
        if ($clave !== null && $clave !== '') {
            $etiqueta .= ' #' . $clave;
        }

        return '[' . $etiqueta . '] ' . $texto;
    }

    /**
     * Inversa de mensaje(). Devuelve null si el prefijo entre corchetes no es válido.
     *
     * @return array{accion:string,causa:?string,texto:string,clave:?string}|null
     */
    public static function interpretar(string $mensaje): ?array
    {
        if ($mensaje === '' || preg_match('//u', $mensaje) !== 1) {
            return null;
        }
        if (! str_starts_with($mensaje, '[')) {
            $texto = trim($mensaje);

            return $texto === '' ? null : ['accion' => 'nota', 'causa' => null, 'texto' => $texto, 'clave' => null];
        }
        $fin = strpos($mensaje, ']');
        if ($fin === false) {
            return null;
        }
        $interior = trim(substr($mensaje, 1, $fin - 1));
        $texto = trim(substr($mensaje, $fin + 1));
        if ($texto === '') {
            return null;
        }
        $clave = null;
        if (preg_match('/\s+#([A-Za-z0-9_-]{6,40})$/', $interior, $m)) {
            $clave = $m[1];
            $interior = substr($interior, 0, -strlen($m[0]));
        }
        $interior = trim($interior);
        $partes = explode('·', $interior, 2);
        $accionTxt = strtoupper(trim($partes[0]));
        $accion = array_search($accionTxt, self::ACCIONES, true);
        if ($accion === false) {
            return null;
        }
        $causaTxt = null;
        if (count($partes) === 2) {
            $resto = trim($partes[1]);
            $causaTxt = preg_match('/^causa:\s*(.*)$/iu', $resto, $mc) ? trim($mc[1]) : '';
        }
        $causa = null;
        if ($accion === 'cierre') {
            $causa = self::resolverCausa($causaTxt) ?? 'Sin clasificar';
        }

        return ['accion' => $accion, 'causa' => $causa, 'texto' => $texto, 'clave' => $clave];
    }

    private static function resolverCausa(?string $valor): ?string
    {
        if ($valor === null || trim($valor) === '') {
            return null;
        }
        $normal = mb_strtolower(trim($valor), 'UTF-8');
        foreach (self::CAUSAS as $clave => $etiqueta) {
            if ($normal === mb_strtolower($clave, 'UTF-8') || $normal === mb_strtolower($etiqueta, 'UTF-8')) {
                return $etiqueta;
            }
        }

        return null;
    }

    public static function limpiarTexto(string $texto): string
    {
        $texto = str_replace("\r\n", "\n", $texto);
        $texto = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $texto);

        return trim($texto);
    }

    public static function idEntrada(string $codigo, array $entrada): string
    {
        $accion = (string) ($entrada['accion'] ?? '');
        $clave = $entrada['clave'] ?? null;
        if ($clave !== null && $clave !== '') {
            $base = [$codigo, $accion, (string) $clave];
        } else {
            $base = [
                $codigo,
                $accion,
                (string) ($entrada['fecha'] ?? ''),
                $entrada['causa'] ?? null,
                (string) ($entrada['texto'] ?? ''),
                (string) ($entrada['usuario'] ?? ''),
            ];
        }

        return substr(sha1(serialize($base)), 0, 16);
    }

    public static function derivar(array $incidente): array
    {
        $codigo = (string) ($incidente['codigo'] ?? '');
        $crudas = array_values(array_filter((array) ($incidente['entradas'] ?? []), 'is_array'));
        $prioridad = ['apertura' => 0, 'nota' => 1, 'cierre' => 2];
        $conIndice = [];
        foreach ($crudas as $i => $e) {
            $conIndice[] = ['i' => $i, 'e' => $e];
        }
        usort($conIndice, static function (array $a, array $b) use ($prioridad): int {
            $ea = $a['e'];
            $eb = $b['e'];
            $c = strcmp((string) ($ea['fecha'] ?? ''), (string) ($eb['fecha'] ?? ''));
            if ($c !== 0) {
                return $c;
            }
            $pa = $prioridad[$ea['accion'] ?? ''] ?? 3;
            $pb = $prioridad[$eb['accion'] ?? ''] ?? 3;
            if ($pa !== $pb) {
                return $pa <=> $pb;
            }
            $c = strcmp((string) ($ea['registrada'] ?? ''), (string) ($eb['registrada'] ?? ''));
            if ($c !== 0) {
                return $c;
            }

            return $a['i'] <=> $b['i'];
        });
        $entradas = array_map(static fn (array $x): array => $x['e'], $conIndice);

        $primera = $entradas[0] ?? null;
        $abierto = null;
        $titulo = '';
        foreach ($entradas as $e) {
            if (($e['accion'] ?? '') === 'apertura') {
                $abierto = (string) ($e['fecha'] ?? '');
                $titulo = (string) ($e['texto'] ?? '');
                break;
            }
        }
        if ($abierto === null && $primera !== null) {
            $abierto = (string) ($primera['fecha'] ?? '');
            $titulo = (string) ($primera['texto'] ?? '');
        }

        // sin ninguna apertura (historial incompleto) el primer intervalo empieza en la primera entrada
        $hayApertura = in_array('apertura', array_column($entradas, 'accion'), true);
        $abiertoAhora = ! $hayApertura && $abierto !== null;
        $intervalos = $abiertoAhora ? [[$abierto, null]] : [];
        $causa = null;
        $suma = 0;
        foreach ($entradas as $e) {
            $accion = $e['accion'] ?? '';
            if ($accion === 'apertura') {
                if (! $abiertoAhora) {
                    $abiertoAhora = true;
                    $intervalos[] = [(string) ($e['fecha'] ?? ''), null];
                }
            } elseif ($accion === 'cierre') {
                $causa = $e['causa'] ?? null;   // un cierre repetido corrige la causa, no la duración
                if (! $abiertoAhora) {
                    continue;
                }
                $idx = count($intervalos) - 1;
                $desde = $intervalos[$idx][0];
                $hasta = (string) ($e['fecha'] ?? '');
                $intervalos[$idx][1] = $hasta;
                $suma += max(0, (int) strtotime($hasta) - (int) strtotime($desde));
                $abiertoAhora = false;
            }
        }
        $cerrado = $intervalos !== [] && ! $abiertoAhora;
        $cerradoFecha = $cerrado ? $intervalos[count($intervalos) - 1][1] : null;
        $segundos = $cerrado ? $suma : null;

        $equipos = [];
        foreach ($entradas as $e) {
            foreach ((array) ($e['equipos'] ?? []) as $eq) {
                if (! is_array($eq) || ! array_key_exists('id', $eq)) {
                    continue;
                }
                $id = $eq['id'];
                if (! array_key_exists($id, $equipos)) {
                    $equipos[$id] = ['id' => $id, 'nombre' => ''];
                }
                if (array_key_exists('nombre', $eq)) {
                    $equipos[$id]['nombre'] = (string) $eq['nombre'];
                }
            }
        }

        return [
            'codigo' => $codigo,
            'titulo' => $titulo,
            'estado' => $cerrado ? 'cerrado' : 'abierto',
            'abierto' => $abierto,
            'cerrado' => $cerradoFecha,
            'causa' => $causa,
            'segundos' => $segundos,
            'intervalos' => $intervalos,
            'equipos' => array_values($equipos),
            'entradas' => $entradas,
            'n_entradas' => count($entradas),
        ];
    }

    /** @return list<string> códigos INC-AAAA-NNN nombrados en un texto libre, sin repetir */
    public static function codigosEnTexto(string $texto): array
    {
        preg_match_all('/(?<![A-Z0-9-])INC-\d{4}-\d{3,5}(?![A-Z0-9])/i', $texto, $m);

        return array_values(array_unique(array_map('strtoupper', $m[0])));
    }

    /** @return list<string> códigos nombrados en las notas de Ack de una alerta; las de UnAck no cuentan */
    public static function codigosDeNotas(string $nota): array
    {
        $texto = '';
        $vale = true;
        foreach (preg_split('/\R/', $nota) as $linea) {
            // cada nota empieza con "fecha - Ack (usuario) …" y puede seguir en más renglones
            if (preg_match('/ - (Un)?Ack \(/', $linea, $m)) {
                $vale = empty($m[1]);
            }
            $texto .= $vale ? $linea . "\n" : '';
        }

        return self::codigosEnTexto($texto);
    }

    /** @return list<int> ids de alertas asociadas por código que todavía no tienen su recuperación */
    public static function sinRecuperar(array $incidente): array
    {
        $abiertas = [];
        foreach ($incidente['alertas']['lista'] ?? [] as $a) {
            if (! empty($a['por_codigo'])) {
                $k = $a['device_id'] . "\0" . $a['rule'];
                if ($a['state'] === 'recuperada') {
                    unset($abiertas[$k]);
                } else {
                    $abiertas[$k] = (int) $a['id'];
                }
            }
        }

        return array_values($abiertas);
    }

    /** La apertura (o reapertura) más reciente del incidente. */
    public static function ultimaApertura(array $incidente): ?array
    {
        $ultima = null;
        foreach ($incidente['entradas'] ?? [] as $e) {
            if ($e['accion'] === 'apertura' && ($ultima === null || $e['fecha'] >= $ultima['fecha'])) {
                $ultima = $e;
            }
        }

        return $ultima;
    }
}
