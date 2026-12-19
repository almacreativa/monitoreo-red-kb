<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

// Sincroniza la Bitácora con el eventlog e imprime una sola línea JSON.

use App\Plugins\Bitacora\Support\Incidents;

try {
    require __DIR__ . '/arranque.php';
    $resultado = Incidents::sincronizar(true);
    $linea = json_encode($resultado, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo ($linea === false ? '{"error":"no se pudo serializar el resultado"}' : $linea) . PHP_EOL;
    exit(! empty($resultado['ocupado']) ? 1 : 0);
} catch (\Throwable $e) {
    $linea = json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo ($linea === false ? '{"error":"error interno"}' : $linea) . PHP_EOL;
    exit(1);
}
