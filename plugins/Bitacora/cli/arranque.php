<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

// Levanta Laravel en consola usando la instalación de LibreNMS.

$dir = getenv('LIBRENMS_DIR') ?: '/opt/librenms';
$dir = rtrim((string) $dir, '/');
if (! is_file($dir . '/vendor/autoload.php')) {
    throw new \RuntimeException("No se encontró LibreNMS en {$dir}");
}
require_once $dir . '/vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
    $prefijo = 'App\\Plugins\\Bitacora\\Support\\';
    if (! str_starts_with($class, $prefijo)) {
        return;
    }
    $archivo = __DIR__ . '/../Support/' . substr($class, strlen($prefijo)) . '.php';
    if (is_file($archivo)) {
        require_once $archivo;
    }
});

if (! defined('LARAVEL_START')) {
    define('LARAVEL_START', microtime(true));
}
$app = require $dir . '/bootstrap/app.php';
$kernel = $app->make(\Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

return $app;
