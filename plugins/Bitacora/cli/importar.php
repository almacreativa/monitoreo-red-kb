<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

// Importa entradas de rescate al almacén de la Bitácora.
// Uso: php importar.php <archivo|-> [--simular]

use App\Models\Device;
use App\Plugins\Bitacora\Support\Almacen;
use App\Plugins\Bitacora\Support\Incidents;
use App\Plugins\Bitacora\Support\Ingesta;
use App\Plugins\Bitacora\Support\Modelo;

function bitacora_copiar_almacen(string $origen, string $destino, bool $raiz = true): void
{
    if (! is_dir($destino) && ! mkdir($destino, 0777, true) && ! is_dir($destino)) {
        throw new \RuntimeException("No se pudo crear {$destino}");
    }
    if (! is_dir($origen)) {
        return;
    }
    foreach (scandir($origen) ?: [] as $nombre) {
        if ($nombre === '.' || $nombre === '..' || $nombre === '.lock') {
            continue;
        }
        $src = $origen . DIRECTORY_SEPARATOR . $nombre;
        $dst = $destino . DIRECTORY_SEPARATOR . $nombre;
        if (is_dir($src)) {
            bitacora_copiar_almacen($src, $dst, false);
        } elseif (is_file($src)) {
            if (! copy($src, $dst)) {
                throw new \RuntimeException("No se pudo copiar {$src}");
            }
        }
    }
}

function bitacora_borrar_dir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $nombre) {
        if ($nombre === '.' || $nombre === '..') {
            continue;
        }
        $ruta = $dir . DIRECTORY_SEPARATOR . $nombre;
        if (is_dir($ruta)) {
            bitacora_borrar_dir($ruta);
        } else {
            @unlink($ruta);
        }
    }
    @rmdir($dir);
}

$archivo = null;
$simular = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--simular') {
        $simular = true;
        continue;
    }
    if ($arg === '-') {
        if ($archivo !== null) {
            fwrite(STDERR, "Uso: importar.php <archivo|-> [--simular]\n");
            exit(2);
        }
        $archivo = '-';
        continue;
    }
    if (str_starts_with($arg, '--')) {
        fwrite(STDERR, "Opción desconocida: {$arg}\n");
        exit(2);
    }
    if ($archivo === null) {
        $archivo = $arg;
    } else {
        fwrite(STDERR, "Uso: importar.php <archivo|-> [--simular]\n");
        exit(2);
    }
}
if ($archivo === null) {
    fwrite(STDERR, "Uso: importar.php <archivo|-> [--simular]\n");
    exit(2);
}

$contenido = $archivo === '-' ? stream_get_contents(STDIN) : @file_get_contents($archivo);
if ($contenido === false) {
    fwrite(STDERR, "No se pudo leer {$archivo}\n");
    exit(1);
}
try {
    $datos = json_decode($contenido, true, 512, JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    fwrite(STDERR, 'JSON inválido: ' . $e->getMessage() . "\n");
    exit(1);
}
if (! is_array($datos) || ! isset($datos['entradas']) || ! is_array($datos['entradas'])) {
    fwrite(STDERR, "El archivo debe tener el arreglo \"entradas\".\n");
    exit(1);
}
$filas = array_values(array_filter($datos['entradas'], 'is_array'));
$nombresArchivo = is_array($datos['equipos'] ?? null) ? $datos['equipos'] : [];

$raiz = getenv('BITACORA_DIR') ?: '/data/bitacora';
$temporal = null;
$salida = 0;

try {
    require __DIR__ . '/arranque.php';

    if ($simular) {
        $temporal = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'bitacora-sim-' . bin2hex(random_bytes(6));
        bitacora_copiar_almacen($raiz, $temporal);
        $raiz = $temporal;
    }

    $ids = [];
    foreach ($filas as $fila) {
        $id = (int) ($fila['device_id'] ?? 0);
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }
    $nombresEquipos = [];
    if ($ids !== []) {
        foreach (Device::whereIn('device_id', array_values($ids))->get(['device_id', 'display', 'hostname']) as $device) {
            $nombre = $device->displayName();
            $nombresEquipos[(int) $device->device_id] = $nombre !== '' ? $nombre : '#' . $device->device_id;
        }
    }
    $nombreEquipo = function (int $id) use ($nombresEquipos, $nombresArchivo): string {
        if (isset($nombresEquipos[$id]) && $nombresEquipos[$id] !== '') {
            return (string) $nombresEquipos[$id];
        }
        $archivo = $nombresArchivo[(string) $id] ?? $nombresArchivo[$id] ?? null;
        if (is_scalar($archivo) && trim((string) $archivo) !== '') {
            return (string) $archivo;
        }

        return "#{$id}";
    };
    $autorizado = static fn (?string $usuario): bool => Incidents::autorizado($usuario);

    $almacen = new Almacen($raiz);
    $ingesta = new Ingesta($almacen);
    $resultado = $ingesta->procesar($filas, $nombreEquipo, $autorizado, 'rescate', true);

    // todos los incidentes mencionados en el archivo, aunque esta vez no haya habido cambios
    $listaCodigos = array_unique(array_merge($resultado['codigos'], array_filter(array_column($filas, 'reference'),
        fn ($c) => preg_match(Modelo::CODE_RE, (string) $c) && $almacen->leer($c) !== null)));
    sort($listaCodigos);

    $congeladas = $listaCodigos === [] ? 0 : Incidents::congelarAlertas($almacen, $listaCodigos, false);

    foreach ($listaCodigos as $codigo) {
        $inc = $almacen->leer($codigo);
        $d = Modelo::derivar($inc);
        printf("%s: %s, %d entrada(s), %d evento(s), %d equipo(s), %d alerta(s)\n", $codigo, $d['estado'], $d['n_entradas'],
            array_sum(array_map(fn ($e) => count($e['eventos']), $inc['entradas'])), count($d['equipos']), count($inc['alertas']['lista'] ?? []));
    }
    if (($resultado['rechazadas'] ?? []) !== []) {
        fwrite(STDERR, 'Rechazadas: ' . json_encode($resultado['rechazadas'], JSON_UNESCAPED_UNICODE) . PHP_EOL);
        $salida = 1;
    }
    fwrite(STDERR, 'Nuevas: ' . (int) ($resultado['nuevas'] ?? 0)
        . ' · Unidas: ' . (int) ($resultado['unidas'] ?? 0)
        . ' · Alertas congeladas: ' . $congeladas . PHP_EOL);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
    $salida = 1;
} finally {
    if ($temporal !== null) {
        bitacora_borrar_dir($temporal);
    }
}

exit($salida);
