<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

namespace App\Plugins\Bitacora\Support;

use DateTimeImmutable;

/** Cálculos de reportes de la Bitácora: puro, sin Laravel ni acceso a disco. */
class Reportes
{
    /** Valida una fecha 'Y-m-d' (rechaza días imposibles como 2026-02-30). */
    public static function fecha(?string $texto): ?string
    {
        if ($texto === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $texto, $m) !== 1) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $texto : null;
    }

    /**
     * Lee el período pedido; una fecha inválida es un error, nunca "sin filtro".
     *
     * @return array{0:?string,1:?string,2:?string} desde, hasta, error
     */
    public static function rango(mixed $desde, mixed $hasta): array
    {
        $fechas = [];
        foreach (['desde' => $desde, 'hasta' => $hasta] as $nombre => $valor) {
            $fechas[$nombre] = is_string($valor) ? self::fecha(trim($valor)) : null;
            if ($fechas[$nombre] === null && $valor !== null && $valor !== '') {
                return [null, null, "La fecha «{$nombre}» no es válida."];
            }
        }
        if ($fechas['desde'] !== null && $fechas['hasta'] !== null && $fechas['desde'] > $fechas['hasta']) {
            return [null, null, 'La fecha «desde» es posterior a «hasta».'];
        }

        return [$fechas['desde'], $fechas['hasta'], null];
    }

    /**
     * Calcula los totales del período (por apertura, inclusive en días).
     * Un incidente pertenece a la fecha de su apertura; los excluidos por
     * duración imposible no entran en las estadísticas de duración.
     */
    public static function calcular(array $indice, ?string $desde = null, ?string $hasta = null, ?string $ahora = null): array
    {
        $desde = self::fecha($desde);
        $hasta = self::fecha($hasta);
        $tsAhora = self::timestamp($ahora ?? date('Y-m-d H:i:s'));

        $items = [];
        foreach ($indice as $clave => $item) {
            if (! is_array($item)) {
                continue;
            }
            if (! isset($item['codigo'])) {
                $item['codigo'] = (string) $clave;
            }
            $items[] = $item;
        }
        usort($items, static fn (array $a, array $b): int => strcmp((string) $a['codigo'], (string) $b['codigo']));

        $total = 0;
        $cerrados = 0;
        $abiertos = 0;
        $suma = 0;
        $duraciones = [];
        $maximo = null;
        $abiertosLista = [];
        $excluidos = [];
        $incluidos = [];

        foreach ($items as $item) {
            $codigo = (string) $item['codigo'];
            $abierto = (string) ($item['abierto'] ?? '');
            $dia = substr($abierto, 0, 10);
            if (self::fecha($dia) === null) {
                $excluidos[] = $codigo;
                continue;
            }
            if ($desde !== null && $dia < $desde) {
                continue;
            }
            if ($hasta !== null && $dia > $hasta) {
                continue;
            }
            $total++;
            $cerrado = ($item['estado'] ?? '') === 'cerrado';
            if (! $cerrado) {
                $abiertos++;
                $t = self::timestamp($abierto);
                if ($t === null || $tsAhora === null || $t > $tsAhora) {
                    $excluidos[] = $codigo;
                    continue;
                }
                $abiertosLista[] = [
                    'codigo' => $codigo,
                    'titulo' => (string) ($item['titulo'] ?? ''),
                    'abierto' => $abierto,
                    'antiguedad' => $tsAhora - $t,
                ];
                $incluidos[] = [
                    'abierto' => $abierto,
                    'estado' => 'abierto',
                    'causa' => null,
                    'segundos' => null,
                    'equipos' => (array) ($item['equipos'] ?? []),
                ];
                continue;
            }
            $cerrados++;
            $segundos = self::duracion($item);
            if ($segundos === null) {
                $excluidos[] = $codigo;
                continue;
            }
            $suma += $segundos;
            $duraciones[] = $segundos;
            if ($maximo === null || $segundos > $maximo['segundos']) {
                $maximo = ['codigo' => $codigo, 'segundos' => $segundos];
            }
            $incluidos[] = [
                'abierto' => $abierto,
                'estado' => 'cerrado',
                'causa' => $item['causa'] ?? null,
                'segundos' => $segundos,
                'equipos' => (array) ($item['equipos'] ?? []),
            ];
        }

        usort($abiertosLista, static function (array $a, array $b): int {
            $c = $b['antiguedad'] <=> $a['antiguedad'];

            return $c !== 0 ? $c : strcmp($a['codigo'], $b['codigo']);
        });
        $n = count($duraciones);
        sort($duraciones, SORT_NUMERIC);

        return [
            'desde' => $desde,
            'hasta' => $hasta,
            'total' => $total,
            'cerrados' => $cerrados,
            'abiertos' => $abiertos,
            'media' => $n > 0 ? (int) round($suma / $n) : null,
            'mediana' => self::mediana($duraciones),
            'maximo' => $maximo,
            'suma' => $suma,
            'por_causa' => self::porCausa($incluidos),
            'por_equipo' => self::porEquipo($incluidos),
            'por_mes' => self::porMes($incluidos),
            'abiertos_lista' => $abiertosLista,
            'excluidos' => $excluidos,
        ];
    }

    /**
     * CSV RFC 4180 (UTF-8 con BOM, coma, CRLF) con una fila por incidente.
     * Las celdas que empiezan como fórmula se neutralizan con un apóstrofo.
     */
    public static function csv(array $indice, ?string $desde = null, ?string $hasta = null): string
    {
        $desde = self::fecha($desde);
        $hasta = self::fecha($hasta);
        $items = [];
        foreach ($indice as $clave => $item) {
            if (! is_array($item)) {
                continue;
            }
            if (! isset($item['codigo'])) {
                $item['codigo'] = (string) $clave;
            }
            $dia = substr((string) ($item['abierto'] ?? ''), 0, 10);
            $valida = self::fecha($dia) !== null;
            if ($desde !== null || $hasta !== null) {
                if (! $valida) {
                    continue;
                }
                if ($desde !== null && $dia < $desde) {
                    continue;
                }
                if ($hasta !== null && $dia > $hasta) {
                    continue;
                }
            }
            $items[] = $item;
        }
        usort($items, static function (array $a, array $b): int {
            $c = strcmp((string) ($a['abierto'] ?? ''), (string) ($b['abierto'] ?? ''));

            return $c !== 0 ? $c : strcmp((string) $a['codigo'], (string) $b['codigo']);
        });

        $columnas = ['codigo', 'estado', 'titulo', 'causa', 'abierto', 'cerrado',
            'duracion_segundos', 'duracion_horas', 'equipos', 'n_entradas'];
        $salida = "\xEF\xBB\xBF" . implode(',', $columnas) . "\r\n";
        foreach ($items as $item) {
            $cerrado = ($item['estado'] ?? '') === 'cerrado';
            if ($cerrado) {
                $causa = trim((string) ($item['causa'] ?? ''));
                $causa = $causa !== '' ? $causa : 'Sin clasificar';
            } else {
                $causa = '(abierto)';
            }
            $segundos = $cerrado ? self::duracion($item) : null;
            $equipos = self::equiposDe((array) ($item['equipos'] ?? []));
            $nombres = [];
            foreach ($equipos as $id => $nombre) {
                $nombres[] = $nombre !== '' ? $nombre : "equipo {$id}";
            }
            $celdas = [
                $item['codigo'],
                (string) ($item['estado'] ?? ''),
                (string) ($item['titulo'] ?? ''),
                $causa,
                (string) ($item['abierto'] ?? ''),
                (string) ($item['cerrado'] ?? ''),
                $segundos === null ? '' : (string) $segundos,
                $segundos === null ? '' : number_format($segundos / 3600, 2, '.', ''),
                implode('; ', $nombres),
                (string) (int) ($item['n_entradas'] ?? 0),
            ];
            $salida .= implode(',', array_map([self::class, 'celdaCsv'], $celdas)) . "\r\n";
        }

        return $salida;
    }

    private static function celdaCsv(mixed $valor): string
    {
        $texto = (string) $valor;
        if ($texto !== '' && in_array($texto[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $texto = "'" . $texto;
        }
        if (preg_match('/[",\r\n]/', $texto) === 1) {
            $texto = '"' . str_replace('"', '""', $texto) . '"';
        }

        return $texto;
    }

    /** @param list<array<string,mixed>> $incluidos */
    private static function porCausa(array $incluidos): array
    {
        $grupos = [];
        foreach ($incluidos as $inc) {
            if ($inc['estado'] === 'cerrado') {
                $causa = trim((string) ($inc['causa'] ?? ''));
                $nombre = $causa !== '' ? $causa : 'Sin clasificar';
            } else {
                $nombre = '(abierto)';
            }
            $grupos[$nombre][] = $inc;
        }
        $filas = [];
        foreach ($grupos as $nombre => $lista) {
            $filas[] = array_merge(['nombre' => (string) $nombre], self::estadisticas($lista));
        }

        return self::ordenarGrupos($filas, 'nombre');
    }

    /** @param list<array<string,mixed>> $incluidos */
    private static function porEquipo(array $incluidos): array
    {
        $grupos = [];
        $nombres = [];
        foreach ($incluidos as $inc) {
            foreach (self::equiposDe($inc['equipos']) as $id => $nombre) {
                $grupos[$id][] = $inc;
                if ($nombre !== '') {
                    $nombres[$id] = $nombre;
                }
            }
        }
        $filas = [];
        foreach ($grupos as $id => $lista) {
            $filas[] = array_merge([
                'id' => $id,
                'nombre' => $nombres[$id] ?? "equipo {$id}",
            ], self::estadisticas($lista));
        }
        usort($filas, static function (array $a, array $b): int {
            $c = $b['suma'] <=> $a['suma'];
            if ($c !== 0) {
                return $c;
            }
            $c = $b['incidentes'] <=> $a['incidentes'];
            if ($c !== 0) {
                return $c;
            }

            return $a['id'] <=> $b['id'];
        });

        return $filas;
    }

    /** @param list<array<string,mixed>> $incluidos */
    private static function porMes(array $incluidos): array
    {
        if ($incluidos === []) {
            return [];
        }
        $grupos = [];
        foreach ($incluidos as $inc) {
            $mes = substr((string) $inc['abierto'], 0, 7);
            $grupos[$mes][] = $inc;
        }
        $meses = array_keys($grupos);
        sort($meses);
        $min = (string) $meses[0];
        $max = (string) $meses[count($meses) - 1];
        $y = (int) substr($min, 0, 4);
        $m = (int) substr($min, 5, 2);
        $filas = [];
        while (true) {
            $clave = sprintf('%04d-%02d', $y, $m);
            $filas[] = array_merge(['mes' => $clave], self::estadisticas($grupos[$clave] ?? []));
            if ($clave === $max) {
                break;
            }
            $m++;
            if ($m > 12) {
                $m = 1;
                $y++;
            }
        }

        return $filas;
    }

    /** @param list<array<string,mixed>> $lista */
    private static function estadisticas(array $lista): array
    {
        $cerrados = 0;
        $suma = 0;
        $duraciones = [];
        foreach ($lista as $inc) {
            if ($inc['estado'] !== 'cerrado' || $inc['segundos'] === null) {
                continue;
            }
            $cerrados++;
            $suma += (int) $inc['segundos'];
            $duraciones[] = (int) $inc['segundos'];
        }
        $n = count($duraciones);
        sort($duraciones, SORT_NUMERIC);

        return [
            'incidentes' => count($lista),
            'cerrados' => $cerrados,
            'suma' => $suma,
            'media' => $n > 0 ? (int) round($suma / $n) : null,
            'mediana' => self::mediana($duraciones),
        ];
    }

    /** @param list<array<string,mixed>> $filas */
    private static function ordenarGrupos(array $filas, string $campoNombre): array
    {
        usort($filas, static function (array $a, array $b) use ($campoNombre): int {
            $c = $b['suma'] <=> $a['suma'];
            if ($c !== 0) {
                return $c;
            }
            $c = $b['incidentes'] <=> $a['incidentes'];
            if ($c !== 0) {
                return $c;
            }

            return strcmp((string) $a[$campoNombre], (string) $b[$campoNombre]);
        });

        return $filas;
    }

    /**
     * Equipos únicos por id, conservando el último nombre no vacío.
     *
     * @return array<int|string,string>
     */
    private static function equiposDe(array $equipos): array
    {
        $unicos = [];
        foreach ($equipos as $eq) {
            if (! is_array($eq) || ! array_key_exists('id', $eq)) {
                continue;
            }
            $id = $eq['id'];
            $nombre = (string) ($eq['nombre'] ?? '');
            if (! array_key_exists($id, $unicos) || $nombre !== '') {
                $unicos[$id] = $nombre;
            }
        }

        return $unicos;
    }

    /** @param list<int> $ordenadas */
    private static function mediana(array $ordenadas): ?int
    {
        $n = count($ordenadas);
        if ($n === 0) {
            return null;
        }
        $mitad = intdiv($n, 2);
        if ($n % 2 === 1) {
            return $ordenadas[$mitad];
        }

        return (int) round(($ordenadas[$mitad - 1] + $ordenadas[$mitad]) / 2);
    }

    /** Duración en segundos desde los intervalos; null si es negativa o imposible. */
    private static function duracion(array $item): ?int
    {
        $intervalos = $item['intervalos'] ?? null;
        if (is_array($intervalos) && $intervalos !== []) {
            $suma = 0;
            foreach ($intervalos as $iv) {
                if (! is_array($iv) || ! isset($iv[0])) {
                    return null;
                }
                $hasta = $iv[1] ?? null;
                if ($hasta === null) {
                    continue;
                }
                $t0 = self::timestamp((string) $iv[0]);
                $t1 = self::timestamp((string) $hasta);
                if ($t0 === null || $t1 === null || $t1 < $t0) {
                    return null;
                }
                $suma += $t1 - $t0;
            }

            return $suma;
        }
        $segundos = $item['segundos'] ?? null;
        if (is_int($segundos) || (is_string($segundos) && ctype_digit($segundos))) {
            $segundos = (int) $segundos;

            return $segundos >= 0 ? $segundos : null;
        }

        return null;
    }

    /** Timestamp estricto de 'Y-m-d H:i:s'; null si el texto no es una fecha válida. */
    private static function timestamp(?string $texto): ?int
    {
        if ($texto === null || $texto === '') {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $texto);
        if ($d === false || $d->format('Y-m-d H:i:s') !== $texto) {
            return null;
        }

        return $d->getTimestamp();
    }

    /** Duración legible: '58 min', '2 h 14 min', '3 d 4 h', '—' si no hay dato. */
    public static function humano(?int $segundos): string
    {
        if ($segundos === null || $segundos < 0) {
            return '—';
        }
        if ($segundos < 30) {
            return '< 1 min';
        }
        if ($segundos < 3600) {
            $minutos = (int) round($segundos / 60);

            return $minutos >= 60 ? '1 h' : "{$minutos} min";
        }
        if ($segundos < 86400) {
            $horas = intdiv($segundos, 3600);
            $minutos = (int) round(($segundos % 3600) / 60);
            if ($minutos === 60) {
                $horas++;
                $minutos = 0;
            }

            return $minutos === 0 ? "{$horas} h" : "{$horas} h {$minutos} min";
        }
        $dias = intdiv($segundos, 86400);
        $horas = (int) round(($segundos % 86400) / 3600);
        if ($horas === 24) {
            $dias++;
            $horas = 0;
        }

        return $horas === 0 ? "{$dias} d" : "{$dias} d {$horas} h";
    }
}
