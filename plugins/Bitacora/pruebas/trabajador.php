<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

declare(strict_types=1);

spl_autoload_register(static function (string $clase): void {
    $prefijo = 'App\\Plugins\\Bitacora\\Support\\';
    if (! str_starts_with($clase, $prefijo)) {
        return;
    }
    $archivo = dirname(__DIR__) . '/Support/' . str_replace('\\', '/', substr($clase, strlen($prefijo))) . '.php';
    if (is_file($archivo)) {
        require $archivo;
    }
});

use App\Plugins\Bitacora\Support\Almacen;

$dir = (string) ($argv[1] ?? '');
$modo = (string) ($argv[2] ?? '');
$worker = (int) ($argv[3] ?? 0);
$cantidad = (int) ($argv[4] ?? 0);
$codigo = (string) ($argv[5] ?? 'INC-2026-001');

$a = new Almacen($dir);

if ($modo === 'reservar') {
    for ($i = 0; $i < $cantidad; $i++) {
        $code = $a->reservarCodigo(2026);
        $id = substr(sha1("reservar|{$worker}|{$i}|" . uniqid('', true)), 0, 16);
        $a->agregar($code, [
            'id' => $id,
            'fecha' => sprintf('2026-12-03 %02d:%02d:%02d', 8 + intdiv($worker, 6), intdiv($i, 60) % 60, ($worker * 25 + $i) % 60),
            'accion' => 'apertura',
            'causa' => null,
            'texto' => "apertura w{$worker} i{$i}",
            'usuario' => "worker{$worker}",
            'origen' => 'api',
            'clave' => null,
            'equipos' => [['id' => $worker + 1, 'nombre' => 'equipo-' . ($worker + 1)]],
            'eventos' => [$worker * 1000 + $i],
            'registrada' => '2026-12-03 08:00:00',
        ]);
    }
} elseif ($modo === 'mismo') {
    for ($i = 0; $i < $cantidad; $i++) {
        $id = substr(sha1("mismo|{$worker}|{$i}|" . uniqid('', true)), 0, 16);
        $a->agregar($codigo, [
            'id' => $id,
            'fecha' => sprintf('2026-12-03 %02d:%02d:%02d', 9, intdiv($i, 60) % 60, ($worker * 25 + $i) % 60),
            'accion' => 'nota',
            'causa' => null,
            'texto' => "entrada w{$worker} i{$i}",
            'usuario' => "worker{$worker}",
            'origen' => 'api',
            'clave' => null,
            'equipos' => [['id' => $worker + 1, 'nombre' => 'equipo-' . ($worker + 1)]],
            'eventos' => [$worker * 1000 + $i],
            'registrada' => '2026-12-03 09:00:00',
        ]);
    }
} else {
    fwrite(STDERR, "modo desconocido\n");
    exit(2);
}

echo json_encode(['worker' => $worker, 'modo' => $modo, 'hechas' => $cantidad]);
