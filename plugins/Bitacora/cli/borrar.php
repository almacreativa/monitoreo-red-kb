<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

// Borra UN incidente (pensado para pruebas): sus filas del eventlog, identificadas por event_id, y su archivo.
// El código queda anotado como borrado: no se reutiliza ni se vuelve a ingerir.
// Uso: php borrar.php INC-AAAA-NNN [--confirmar]     (sin --confirmar solo muestra qué borraría)

use App\Plugins\Bitacora\Support\Incidents;
use App\Plugins\Bitacora\Support\Modelo;
use Illuminate\Support\Facades\DB;

try {
    $codigo = strtoupper($argv[1] ?? '');
    require __DIR__ . '/arranque.php';
    $almacen = Incidents::almacen();
    $incidente = preg_match(Modelo::CODE_RE, $codigo) ? $almacen->leer($codigo) : null;
    if ($incidente === null) {
        fwrite(STDERR, "No existe el incidente «{$codigo}». Uso: borrar.php INC-AAAA-NNN [--confirmar]\n");
        exit(2);
    }
    $d = Modelo::derivar($incidente);
    $ids = array_merge(...array_map(fn ($e) => $e['eventos'], $incidente['entradas']));
    $filas = fn () => DB::table('eventlog')->whereIn('event_id', $ids)->where('type', Modelo::TYPE)->where('reference', $codigo);
    echo "{$codigo} · {$d['estado']} · {$d['titulo']}\n  {$d['n_entradas']} entrada(s), {$filas()->count()} fila(s) en el eventlog: " . implode(', ', $ids) . "\n";
    if (($argv[2] ?? '') !== '--confirmar') {
        echo "No se borró nada: agregá --confirmar.\n";
        exit(0);
    }
    $n = $almacen->conBloqueo(function () use ($almacen, $codigo, $filas): int {
        $n = $filas()->delete();
        $almacen->borrar($codigo);

        return $n;
    });
    echo "Borrado: {$n} fila(s) del eventlog y el incidente. Próximo código: {$almacen->proximoCodigo((int) date('Y'))}\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
