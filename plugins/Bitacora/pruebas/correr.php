<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

/*
 * Arnés mínimo de pruebas de la Bitácora (PHP plano, sin PHPUnit).
 * Uso: php pruebas/correr.php [filtro]
 * Cada caso corre en un directorio temporal propio.
 */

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
use App\Plugins\Bitacora\Support\AlmacenException;
use App\Plugins\Bitacora\Support\Ingesta;
use App\Plugins\Bitacora\Support\Modelo;

function afirmar(bool $condicion, string $mensaje = ''): void
{
    if (! $condicion) {
        throw new RuntimeException('Afirmación fallida' . ($mensaje !== '' ? ": {$mensaje}" : ''));
    }
}

function igual(mixed $esperado, mixed $real, string $mensaje = ''): void
{
    if ($esperado !== $real) {
        throw new RuntimeException('Esperado ' . var_export($esperado, true) . ' y fue ' . var_export($real, true)
            . ($mensaje !== '' ? " ({$mensaje})" : ''));
    }
}

function directorioTemporal(): string
{
    $dir = sys_get_temp_dir() . '/bitacora-prueba-' . getmypid() . '-' . bin2hex(random_bytes(4));
    if (! mkdir($dir, 0775, true) && ! is_dir($dir)) {
        throw new RuntimeException("No se pudo crear {$dir}");
    }

    return $dir;
}

function borrarArbol(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        $p = $dir . '/' . $f;
        if (is_dir($p)) {
            borrarArbol($p);
        } else {
            @unlink($p);
        }
    }
    @rmdir($dir);
}

/** @var array<string, callable> $casos */
$casos = [];
function caso(string $nombre, callable $fn): void
{
    global $casos;
    $casos[$nombre] = $fn;
}

function entrada(string $fecha, string $accion, string $texto, array $extra = []): array
{
    static $seq = 0;
    $seq++;

    return array_merge([
        'id' => substr(sha1('entrada-' . $seq . '-' . microtime(true) . '-' . random_int(1, 999999)), 0, 16),
        'fecha' => $fecha,
        'accion' => $accion,
        'causa' => null,
        'texto' => $texto,
        'usuario' => 'operador',
        'origen' => 'web',
        'clave' => null,
        'equipos' => [['id' => 12, 'nombre' => 'router-1']],
        'eventos' => [],
        'registrada' => $fecha,
    ], $extra);
}

function incidenteDe(string $codigo, array $entradas): array
{
    return ['esquema' => 1, 'codigo' => $codigo, 'rev' => count($entradas), 'entradas' => $entradas, 'alertas' => null];
}

// ---------------------------------------------------------------- Modelo

caso('modelo: mensaje/interpretar ida y vuelta', static function (): void {
    afirmar(Modelo::TYPE === 'incidencia');
    igual(8, count(Modelo::CAUSAS));
    igual('APERTURA', Modelo::ACCIONES['apertura']);
    igual('CIERRE', Modelo::ACCIONES['cierre']);

    $textos = [
        'latencia <5 ms',
        'Año nuevo: configuración con acentos íéáóú',
        'texto · con # y [corchetes] dentro',
        "línea 1\nlínea 2\n\nlínea 4",
    ];
    $claves = [null, 'abc123', 'Clave_1-ABC', 'x'.str_repeat('9', 39)];
    foreach ($textos as $texto) {
        foreach ($claves as $clave) {
            $m = Modelo::mensaje('apertura', null, $texto, $clave);
            $i = Modelo::interpretar($m);
            afirmar(is_array($i), "no interpretó: {$m}");
            igual('apertura', $i['accion'], $m);
            igual(null, $i['causa'], $m);
            igual($texto, $i['texto'], $m);
            igual($clave, $i['clave'], $m);

            $m = Modelo::mensaje('nota', 'Energía', $texto, $clave);
            $i = Modelo::interpretar($m);
            igual('nota', $i['accion'], $m);
            igual(null, $i['causa'], 'la causa solo va en cierres');
            igual($texto, $i['texto'], $m);

            foreach (Modelo::CAUSAS as $etiqueta) {
                $m = Modelo::mensaje('cierre', $etiqueta, $texto, $clave);
                $i = Modelo::interpretar($m);
                igual('cierre', $i['accion'], $m);
                igual($etiqueta, $i['causa'], $m);
                igual($texto, $i['texto'], $m);
                igual($clave, $i['clave'], $m);
            }
        }
    }

    igual('[CIERRE · causa: Energía #abc123] texto', Modelo::mensaje('cierre', 'Energía', 'texto', 'abc123'));
    igual('[APERTURA] hola', Modelo::mensaje('apertura', null, 'hola'));

    igual('apertura', Modelo::interpretar('[apertura] hola')['accion'], 'prefijo sin mayúsculas');
    igual('Energía', Modelo::interpretar('[cierre · causa: energia #abc123] hola')['causa'], 'causa por clave');
    igual('Fibra / enlace', Modelo::interpretar('[CIERRE · causa: fibra] hola')['causa']);
    igual('Configuración', Modelo::interpretar('[CIERRE · causa: configuracion] hola')['causa']);
    igual('Sin clasificar', Modelo::interpretar('[CIERRE · causa: inválida] hola')['causa']);
    igual('Sin clasificar', Modelo::interpretar('[CIERRE] hola')['causa']);
    igual('Sin clasificar', Modelo::interpretar('[cierre · causa: ] hola')['causa']);

    $suelto = Modelo::interpretar('una nota sin corchetes');
    igual(['accion' => 'nota', 'causa' => null, 'texto' => 'una nota sin corchetes', 'clave' => null], $suelto);

    igual(null, Modelo::interpretar('[VOLAR] x'), 'acción desconocida');
    igual(null, Modelo::interpretar('[NOTA] '), 'texto vacío');
    igual(null, Modelo::interpretar('[NOTA]'), 'texto vacío');
    igual(null, Modelo::interpretar("[NOTA] \xFF"), 'UTF-8 inválido');
    igual(null, Modelo::interpretar('[APERTURA #ab] x'), 'clave demasiado corta');
    igual(null, Modelo::interpretar('[APERTURA sin cerrar'), 'corchete sin cerrar');
});

caso('modelo: limpiarTexto', static function (): void {
    igual("hola\nmundo\tfin", Modelo::limpiarTexto("  hola\r\nmundo\x00\x07\tfin  "));
    igual('latencia <5 ms', Modelo::limpiarTexto('  latencia <5 ms  '), 'no usa strip_tags');
    igual('ab', Modelo::limpiarTexto("a\rb"), 'CR suelto es control y se quita');
    igual('[31mx y', Modelo::limpiarTexto("\x1B[31mx y\x7F"));
    igual('linea', Modelo::limpiarTexto("linea\n"));
});

caso('modelo: idEntrada', static function (): void {
    $base = ['fecha' => '2026-12-03 08:19:06', 'accion' => 'apertura', 'causa' => null,
        'texto' => 'hola', 'usuario' => 'op', 'clave' => null,
        'equipos' => [['id' => 12, 'nombre' => 'router-1']], 'eventos' => [5414], 'origen' => 'web'];

    $id = Modelo::idEntrada('INC-2026-001', $base);
    afirmar((bool) preg_match('/^[0-9a-f]{16}$/', $id), '16 hex');
    igual($id, Modelo::idEntrada('INC-2026-001', $base), 'determinista');

    $otro = $base;
    $otro['equipos'] = [['id' => 99, 'nombre' => 'otro']];
    $otro['eventos'] = [1, 2, 3];
    $otro['origen'] = 'api';
    $otro['registrada'] = '2027-01-01 00:00:00';
    igual($id, Modelo::idEntrada('INC-2026-001', $otro), 'ignora equipos, eventos, origen y registrada');

    foreach (['fecha' => '2026-12-03 08:19:07', 'accion' => 'nota', 'causa' => 'Energía', 'texto' => 'otra', 'usuario' => 'op2'] as $campo => $valor) {
        $c = $base;
        $c[$campo] = $valor;
        afirmar(Modelo::idEntrada('INC-2026-001', $c) !== $id, "cambia con {$campo}");
    }
    afirmar(Modelo::idEntrada('INC-2026-002', $base) !== $id, 'cambia con el código');

    $conClave = $base;
    $conClave['clave'] = 'abc123';
    $idc = Modelo::idEntrada('INC-2026-001', $conClave);
    afirmar($idc !== $id, 'clave cambia el id');
    $c = $conClave;
    $c['fecha'] = '2030-01-01 00:00:00';
    $c['texto'] = 'otro texto';
    $c['usuario'] = 'otro';
    $c['causa'] = 'Otro';
    igual($idc, Modelo::idEntrada('INC-2026-001', $c), 'con clave depende solo de código+acción+clave');
    $c = $conClave;
    $c['clave'] = 'abc124';
    afirmar(Modelo::idEntrada('INC-2026-001', $c) !== $idc, 'otra clave, otro id');
    $c = $conClave;
    $c['accion'] = 'nota';
    afirmar(Modelo::idEntrada('INC-2026-001', $c) !== $idc, 'otra acción, otro id');
});

caso('modelo: derivar abierto, cerrado y nota post-mortem', static function (): void {
    $t0 = '2026-12-03 08:00:00';
    $t1 = '2026-12-03 09:00:00';
    $t2 = '2026-12-03 10:00:00';

    $d = Modelo::derivar(incidenteDe('INC-2026-001', [
        entrada($t0, 'apertura', 'sin enlace', ['equipos' => [['id' => 12, 'nombre' => 'router-1'], ['id' => 13, 'nombre' => 'sw-1']]]),
    ]));
    igual('INC-2026-001', $d['codigo']);
    igual('sin enlace', $d['titulo']);
    igual('abierto', $d['estado']);
    igual($t0, $d['abierto']);
    igual(null, $d['cerrado']);
    igual(null, $d['causa']);
    igual(null, $d['segundos']);
    igual([[$t0, null]], $d['intervalos']);
    igual(1, $d['n_entradas']);
    igual([['id' => 12, 'nombre' => 'router-1'], ['id' => 13, 'nombre' => 'sw-1']], $d['equipos']);
    afirmar(array_key_exists('entradas', $d), 'derivar incluye entradas');

    $d = Modelo::derivar(incidenteDe('INC-2026-001', [
        entrada($t0, 'apertura', 'sin enlace'),
        entrada($t1, 'cierre', 'resuelto', ['causa' => 'Energía']),
        entrada($t2, 'nota', 'post-mortem: se cambió la fuente'),
    ]));
    igual('cerrado', $d['estado'], 'la nota posterior no reabre');
    igual($t0, $d['abierto']);
    igual($t1, $d['cerrado']);
    igual('Energía', $d['causa']);
    igual(3600, $d['segundos']);
    igual([[$t0, $t1]], $d['intervalos']);
    igual(3, $d['n_entradas']);

    $d = Modelo::derivar(incidenteDe('INC-2026-001', [
        entrada($t0, 'nota', 'primera nota'),
        entrada($t1, 'nota', 'segunda nota'),
    ]));
    igual('abierto', $d['estado']);
    igual($t0, $d['abierto'], 'sin apertura usa la primera entrada');
    igual('primera nota', $d['titulo']);
    igual(null, $d['segundos']);
});

caso('modelo: derivar reapertura, dos intervalos y repetidas', static function (): void {
    $t0 = '2026-12-03 08:00:00';
    $t1 = '2026-12-03 09:00:00';
    $t2 = '2026-12-03 10:00:00';
    $t3 = '2026-12-03 10:30:00';

    $d = Modelo::derivar(incidenteDe('INC-2026-001', [
        entrada($t0, 'apertura', 'primer corte'),
        entrada($t1, 'cierre', 'vuelve', ['causa' => 'Fibra / enlace']),
        entrada($t2, 'apertura', 'se corta de nuevo'),
        entrada($t3, 'cierre', 'final', ['causa' => 'Hardware']),
    ]));
    igual('cerrado', $d['estado']);
    igual('primer corte', $d['titulo']);
    igual($t0, $d['abierto']);
    igual($t3, $d['cerrado']);
    igual('Hardware', $d['causa'], 'causa del último cierre');
    igual([[$t0, $t1], [$t2, $t3]], $d['intervalos']);
    igual(3600 + 1800, $d['segundos']);

    $d = Modelo::derivar(incidenteDe('INC-2026-001', [
        entrada($t0, 'apertura', 'primer corte'),
        entrada($t1, 'cierre', 'vuelve', ['causa' => 'Energía']),
        entrada($t2, 'apertura', 'reabre'),
    ]));
    igual('abierto', $d['estado']);
    igual(null, $d['cerrado']);
    igual(null, $d['segundos'], 'abierto: segundos null');
    igual([[$t0, $t1], [$t2, null]], $d['intervalos']);
    igual('Energía', $d['causa'], 'causa del último cierre aunque esté reabierto');

    $d = Modelo::derivar(incidenteDe('INC-2026-001', [
        entrada($t0, 'apertura', 'primera'),
        entrada($t1, 'apertura', 'repetida estando abierto'),
        entrada($t2, 'cierre', 'cierra', ['causa' => 'Otro']),
    ]));
    igual([[$t0, $t2]], $d['intervalos'], 'apertura estando abierto no inicia otro');
    igual(7200, $d['segundos']);
    igual($t0, $d['abierto']);
    igual('primera', $d['titulo']);

    $d = Modelo::derivar(incidenteDe('INC-2026-001', [
        entrada($t0, 'apertura', 'abre'),
        entrada($t1, 'cierre', 'cierra'),
        entrada($t2, 'cierre', 'cierre repetido'),
    ]));
    igual([[$t0, $t1]], $d['intervalos'], 'cierre estando cerrado no cuenta');
    igual(3600, $d['segundos']);
    igual('cerrado', $d['estado']);
});

caso('modelo: derivar desordenadas, empate de fecha y equipos', static function (): void {
    $t0 = '2026-12-03 08:00:00';
    $t1 = '2026-12-03 09:00:00';
    $a = entrada($t0, 'apertura', 'abre', ['equipos' => [['id' => 12, 'nombre' => 'router-1'], ['id' => 13, 'nombre' => 'sw-1']]]);
    $c = entrada($t1, 'cierre', 'cierra', ['causa' => 'Energía']);
    $n = entrada('2026-12-03 08:30:00', 'nota', 'nota intermedia');

    $ordenado = Modelo::derivar(incidenteDe('INC-2026-001', [$a, $n, $c]));
    $desordenado = Modelo::derivar(incidenteDe('INC-2026-001', [$c, $a, $n]));
    igual($ordenado['entradas'], $desordenado['entradas'], 'entradas ordenadas');
    igual([$a['id'], $n['id'], $c['id']], array_column($desordenado['entradas'], 'id'));
    igual($ordenado['segundos'], $desordenado['segundos']);

    $empate = Modelo::derivar(incidenteDe('INC-2026-001', [
        entrada($t0, 'cierre', 'cierra', ['causa' => 'Otro', 'registrada' => '2026-12-03 08:00:00']),
        entrada($t0, 'apertura', 'abre', ['registrada' => '2026-12-03 08:00:01']),
    ]));
    igual('cerrado', $empate['estado'], 'apertura<cierre en empate de fecha');
    igual([[$t0, $t0]], $empate['intervalos']);
    igual(0, $empate['segundos']);
    igual('abre', $empate['titulo']);

    $n1 = entrada($t0, 'nota', 'primera', ['registrada' => '2026-12-03 08:00:00']);
    $n2 = entrada($t0, 'nota', 'segunda', ['registrada' => '2026-12-03 08:00:01']);
    $d = Modelo::derivar(incidenteDe('INC-2026-001', [$n2, $n1]));
    igual([$n1['id'], $n2['id']], array_column($d['entradas'], 'id'), 'desempata por orden de registro');

    $d = Modelo::derivar(incidenteDe('INC-2026-001', [
        entrada($t0, 'apertura', 'abre', ['equipos' => [['id' => 12, 'nombre' => 'router-1']]]),
        entrada($t1, 'nota', 'cambia nombre', ['equipos' => [['id' => 12, 'nombre' => 'router-1-nuevo'], ['id' => 14, 'nombre' => 'ap-1']]]),
    ]));
    igual([['id' => 12, 'nombre' => 'router-1-nuevo'], ['id' => 14, 'nombre' => 'ap-1']], $d['equipos'], 'último nombre, únicos por id');
});

// ---------------------------------------------------------------- Almacen

function esperaExcepcion(callable $fn, string $clase = AlmacenException::class): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $clase) {
            return;
        }
        throw new RuntimeException('Excepción inesperada ' . get_class($e) . ': ' . $e->getMessage());
    }
    throw new RuntimeException("Se esperaba {$clase} y no se lanzó");
}

caso('almacen: agregar, leer, indice, resumen, adjuntar y congelar', static function (string $dir): void {
    $a = new Almacen($dir, static fn (): string => '2026-12-03 08:20:00');
    igual([], $a->codigos());
    igual([], $a->indice());
    igual(['abiertos' => 0, 'total' => 0], $a->resumen());
    igual([], $a->corruptos());
    igual(1, $a->estado()['esquema']);

    igual('INC-2026-001', $a->proximoCodigo(2026), 'proximo mira sin reservar');
    igual('INC-2026-001', $a->proximoCodigo(2026));
    igual('INC-2026-001', $a->reservarCodigo(2026));
    igual('INC-2026-002', $a->proximoCodigo(2026));

    $e1 = entrada('2026-12-03 08:19:06', 'apertura', 'sin enlace', [
        'id' => '1111111111111111', 'eventos' => [10], 'origen' => 'web', 'registrada' => null,
        'equipos' => [['id' => 12, 'nombre' => 'router-1']],
    ]);
    $r = $a->agregar('INC-2026-001', $e1);
    afirmar($r['nueva']);
    igual('2026-12-03 08:20:00', $r['entrada']['registrada'], 'el reloj inyectado completa registrada');
    $inc = $a->leer('INC-2026-001');
    igual('INC-2026-001', $inc['codigo']);
    igual(1, $inc['rev']);
    igual(1, count($inc['entradas']));
    igual(null, $inc['alertas']);
    igual(['INC-2026-001'], $a->codigos());

    $idx = $a->indice();
    afirmar(isset($idx['INC-2026-001']));
    igual('abierto', $idx['INC-2026-001']['estado']);
    igual(false, $idx['INC-2026-001']['alertas_congeladas']);
    afirmar(! array_key_exists('entradas', $idx['INC-2026-001']), 'el índice no lleva entradas');
    igual(['abiertos' => 1, 'total' => 1], $a->resumen());

    $e2 = entrada('2026-12-03 09:00:00', 'cierre', 'resuelto', [
        'id' => '2222222222222222', 'causa' => 'Energía', 'eventos' => [11],
    ]);
    afirmar($a->agregar('INC-2026-001', $e2)['nueva']);
    igual('cerrado', $a->indice()['INC-2026-001']['estado']);
    igual(['abiertos' => 0, 'total' => 1], $a->resumen());

    $dup = entrada('2026-12-04 08:00:00', 'apertura', 'otro texto distinto', [
        'id' => '1111111111111111', 'eventos' => [10, 12], 'origen' => 'api',
        'equipos' => [['id' => 12, 'nombre' => 'router-1'], ['id' => 13, 'nombre' => 'sw-1']],
    ]);
    $r = $a->agregar('INC-2026-001', $dup);
    afirmar(! $r['nueva'], 'id repetido no es entrada nueva');
    igual('sin enlace', $r['entrada']['texto'], 'la entrada existente no se pisa');
    igual('web', $r['entrada']['origen'], 'no cambia el origen');
    igual(2, count($r['entrada']['equipos']), 'une equipos');
    igual(2, count($r['entrada']['eventos']), 'une eventos sin duplicar 10');
    igual([10, 12], $r['entrada']['eventos']);
    igual(3, $a->leer('INC-2026-001')['rev'], 'bump rev al unir');
    $r = $a->agregar('INC-2026-001', $dup);
    afirmar(! $r['nueva']);
    igual(3, $a->leer('INC-2026-001')['rev'], 'reprocesar la misma entrada no cambia nada');

    $a->adjuntarEventos('INC-2026-001', '2222222222222222', [21, 22]);
    $a->adjuntarEventos('INC-2026-001', '2222222222222222', [22, 23]);
    $ev = $a->leer('INC-2026-001')['entradas'][1]['eventos'];
    igual([11, 21, 22, 23], $ev, 'adjuntar une sin duplicar');

    $a->congelarAlertas('INC-2026-001', [['id' => 1, 'state' => 'disparada']]);
    $inc = $a->leer('INC-2026-001');
    igual('2026-12-03 08:20:00', $inc['alertas']['congeladas']);
    igual([['id' => 1, 'state' => 'disparada']], $inc['alertas']['lista']);
    igual(true, $a->indice()['INC-2026-001']['alertas_congeladas']);

    $reabre = entrada('2026-12-05 07:00:00', 'apertura', 'vuelve a fallar');
    afirmar($a->agregar('INC-2026-001', $reabre)['nueva']);
    afirmar($a->leer('INC-2026-001')['alertas']['vigente'] === false, 'una apertura nueva obliga a recongelar');
    igual(false, $a->indice()['INC-2026-001']['alertas_congeladas']);

    $a->reservarCodigo(2026);
    $a->agregar('INC-2026-002', entrada('2026-12-06 10:00:00', 'apertura', 'más nuevo'));
    igual(['INC-2026-002', 'INC-2026-001'], array_keys($a->indice()), 'más reciente primero');
    igual(['abiertos' => 2, 'total' => 2], $a->resumen());
    igual(['INC-2026-001', 'INC-2026-002'], $a->codigos());
    igual(null, $a->leer('INC-2026-999'));
});

caso('almacen: codigos al vaciar el eventlog y borrar el mas alto', static function (string $dir): void {
    $a = new Almacen($dir);
    $c1 = $a->reservarCodigo(2026);
    $c2 = $a->reservarCodigo(2026);
    $c3 = $a->reservarCodigo(2026);
    igual(['INC-2026-001', 'INC-2026-002', 'INC-2026-003'], [$c1, $c2, $c3]);

    foreach (array_slice($a->codigos(), 0) as $c) {
        @unlink("{$dir}/incidentes/{$c}.json");
    }
    $a->agregar($c3, entrada('2026-12-01 10:00:00', 'apertura', 'abre'));
    @unlink("{$dir}/incidentes/{$c3}.json");
    igual('INC-2026-004', $a->reservarCodigo(2026), 'no repite tras vaciar los archivos');

    $a->agregar('INC-2026-004', entrada('2026-12-01 11:00:00', 'apertura', 'abre'));
    igual('INC-2026-005', $a->reservarCodigo(2026));
    $a->agregar('INC-2026-005', entrada('2026-12-01 12:00:00', 'apertura', 'abre'));
    $borrado = $a->borrar('INC-2026-005');
    igual('INC-2026-005', $borrado['codigo'], 'borrar devuelve el incidente');
    afirmar(! is_file("{$dir}/incidentes/INC-2026-005.json"));
    afirmar(in_array('INC-2026-005', $a->estado()['borrados'], true), 'queda en borrados');
    afirmar(! $a->codigoAceptable('INC-2026-005'), 'código borrado no es aceptable');
    igual('INC-2026-006', $a->proximoCodigo(2026), 'borrar el más alto no libera su número');
    igual('INC-2026-006', $a->reservarCodigo(2026));
    igual(null, $a->leer('INC-2026-005'));

    $a->agregar('INC-2026-020', entrada('2026-12-02 10:00:00', 'apertura', 'importado sin reservar'));
    $a->borrar('INC-2026-020');
    igual('INC-2026-021', $a->proximoCodigo(2026), 'un código importado y borrado tampoco se reutiliza');
    igual('INC-2026-021', $a->reservarCodigo(2026));
});

caso('almacen: codigos con estado corrupto, ausente o .bak roto', static function (string $dir): void {
    $a = new Almacen($dir);
    for ($i = 1; $i <= 5; $i++) {
        $c = $a->reservarCodigo(2026);
        $a->agregar($c, entrada("2026-12-01 1{$i}:00:00", 'apertura', "incidente {$i}"));
    }
    igual('INC-2026-006', $a->proximoCodigo(2026));

    $a->guardarCursor(42);
    file_put_contents("{$dir}/estado.json", '{"esquema":1,"contador":');
    $est = $a->estado();
    igual(42, $est['cursor'], 'estado.json corrupto: usa .bak');
    igual(5, $est['contador'][2026]);
    igual('INC-2026-006', $a->reservarCodigo(2026));
    $a->agregar('INC-2026-006', entrada('2026-12-01 16:00:00', 'apertura', 'seis'));

    unlink("{$dir}/estado.json");
    igual(42, $a->estado()['cursor'], 'estado.json ausente: usa .bak');
    igual('INC-2026-007', $a->reservarCodigo(2026));
    $a->agregar('INC-2026-007', entrada('2026-12-01 17:00:00', 'apertura', 'siete'));

    file_put_contents("{$dir}/estado.json", 'basura');
    file_put_contents("{$dir}/estado.json.bak", '{"roto":');
    $est = $a->estado();
    igual(0, $est['cursor'], 'sin estado ni .bak: cursor 0');
    igual(7, $est['contador'][2026], 'contador reconstruido desde los archivos');
    igual('INC-2026-008', $a->reservarCodigo(2026), 'no repite aunque se pierda estado.json y .bak');
});

caso('modelo: historial incompleto y cierre repetido', static function (): void {
    $e = static fn (string $f, string $a, ?string $c = null) => ['fecha' => "2026-12-01 {$f}:00", 'accion' => $a, 'causa' => $c, 'texto' => 't', 'equipos' => []];
    $d = Modelo::derivar(['codigo' => 'INC-2026-001', 'entradas' => [$e('08:00', 'nota'), $e('09:00', 'cierre', 'Otro')]]);
    igual(['cerrado', 3600], [$d['estado'], $d['segundos']], 'sin apertura se mide desde la primera entrada');
    $d = Modelo::derivar(['codigo' => 'INC-2026-001', 'entradas' => [$e('08:00', 'apertura'), $e('09:00', 'cierre', 'Otro'), $e('11:00', 'cierre', 'Energía')]]);
    igual(['2026-12-01 09:00:00', 3600, 'Energía'], [$d['cerrado'], $d['segundos'], $d['causa']], 'el cierre repetido corrige la causa, no la fecha');
    igual(['abierto', null], [Modelo::derivar(['codigo' => 'INC-2026-001', 'entradas' => []])['estado'], Modelo::derivar(['codigo' => 'INC-2026-001', 'entradas' => []])['segundos']]);
    igual(null, Modelo::interpretar('   '), 'mensaje vacío');
});

caso('almacen: archivo copiado o quitado a mano', static function (string $dir): void {
    $a = new Almacen($dir);
    $a->agregar('INC-2026-001', entrada('2026-12-01 08:00:00', 'apertura', 'uno'));
    $otro = json_decode((string) file_get_contents("{$dir}/incidentes/INC-2026-001.json"), true);
    $otro['codigo'] = 'INC-2026-007';
    file_put_contents("{$dir}/incidentes/INC-2026-007.json", json_encode($otro));
    igual(2, count($a->indice()));
    igual(2, $a->resumen()['total']);
    igual('INC-2026-008', $a->proximoCodigo(2026));
    unlink("{$dir}/incidentes/INC-2026-007.json");
    igual(1, count($a->indice()));
});

caso('almacen: cambio de anio y codigo +100', static function (string $dir): void {
    $a = new Almacen($dir);
    $a->reservarCodigo(2026);
    $a->reservarCodigo(2026);
    igual('INC-2027-001', $a->reservarCodigo(2027), 'cada año arranca en 001');
    igual('INC-2026-003', $a->reservarCodigo(2026));
    igual('INC-2027-002', $a->proximoCodigo(2027));

    afirmar($a->codigoAceptable('INC-2026-103'), 'max 3 + 100');
    afirmar(! $a->codigoAceptable('INC-2026-104'), 'un número mayor a max+100 se rechaza');
    afirmar(! $a->codigoAceptable('INC-26-001'));
    afirmar(! $a->codigoAceptable('INC-2026-1'), 'el formato exige 3 a 5 dígitos');
    afirmar($a->codigoAceptable('INC-2030-100'), 'año sin historia: max 0 + 100');
    afirmar(! $a->codigoAceptable('INC-2030-101'));
    afirmar($a->codigoAceptable('INC-2026-003'));
    igual('INC-2026-004', $a->proximoCodigo(2026), 'un código inaceptable no mueve el contador');
});

caso('almacen: datos corruptos y temporales huerfanos', static function (string $dir): void {
    $a = new Almacen($dir);
    foreach (['INC-2026-001', 'INC-2026-002', 'INC-2026-003'] as $i => $c) {
        $a->reservarCodigo(2026);
        $a->agregar($c, entrada('2026-12-0' . ($i + 1) . ' 08:00:00', 'apertura', "incidente {$c}"));
    }
    $ruta2 = "{$dir}/incidentes/INC-2026-002.json";
    file_put_contents($ruta2, substr((string) file_get_contents($ruta2), 0, 20));

    igual(null, $a->leer('INC-2026-002'), 'un incidente truncado no rompe la lectura');
    igual(['INC-2026-002'], $a->corruptos());
    igual(['INC-2026-001', 'INC-2026-003'], $a->codigos());
    $idx = $a->indice();
    igual(['INC-2026-003', 'INC-2026-002', 'INC-2026-001'], array_keys($idx), 'el índice conserva lo último que supo del corrupto');
    igual(['abiertos' => 3, 'total' => 3], $a->resumen());
    esperaExcepcion(fn () => $a->agregar('INC-2026-002', entrada('2026-12-09 08:00:00', 'nota', 'x')), AlmacenException::class);
    esperaExcepcion(fn () => $a->congelarAlertas('INC-2026-002', []), AlmacenException::class);
    esperaExcepcion(fn () => $a->borrar('INC-2026-002'), AlmacenException::class);
    afirmar(is_file($ruta2), 'el corrupto no se borra ni se sobrescribe');

    unlink("{$dir}/indice.json");
    file_put_contents("{$dir}/indice.json", '{roto');
    igual(2, count($a->indice()), 'índice roto: se regenera');
    $indiceJson = json_decode((string) file_get_contents("{$dir}/indice.json"), true);
    afirmar(is_array($indiceJson) && isset($indiceJson['INC-2026-001']), 'indice.json quedó válido');
    file_put_contents("{$dir}/resumen.json", 'no es json');
    igual(['abiertos' => 2, 'total' => 2], $a->resumen(), 'resumen roto: se regenera');

    file_put_contents("{$dir}/incidentes/INC-2026-099.json.tmp", 'basura temporal');
    file_put_contents("{$dir}/incidentes/.INC-2026-005.json.tmp.1.abc", '{');
    file_put_contents("{$dir}/.estado.json.tmp.1.abc", '{');
    igual(['INC-2026-001', 'INC-2026-003'], $a->codigos(), 'temporales huérfanos ignorados');
    igual(['INC-2026-002'], $a->corruptos());
    igual(null, $a->leer('INC-2026-005'));
    igual(2, count($a->indice()));

    file_put_contents("{$dir}/estado.json", 'roto');
    file_put_contents("{$dir}/estado.json.bak", 'también roto');
    $est = $a->estado();
    igual(3, $est['contador'][2026], 'reconstruye el contador desde los nombres de archivo');
    igual('INC-2026-004', $a->reservarCodigo(2026));

    foreach (['../x', 'INC-2026-001/../../x', 'INC/../x', '/etc/passwd', 'INC-2026-001.json'] as $malo) {
        esperaExcepcion(fn () => $a->leer($malo));
        esperaExcepcion(fn () => $a->agregar($malo, entrada('2026-12-01 00:00:00', 'nota', 'x')));
        esperaExcepcion(fn () => $a->borrar($malo));
        esperaExcepcion(fn () => $a->adjuntarEventos($malo, 'id', [1]));
        esperaExcepcion(fn () => $a->congelarAlertas($malo, []));
    }
});

// ---------------------------------------------------------------- Ingesta

function fila(int $eventId, int $deviceId, string $datetime, string $message, string $reference = '', ?string $username = 'operador'): array
{
    return ['event_id' => $eventId, 'device_id' => $deviceId, 'datetime' => $datetime,
        'message' => $message, 'reference' => $reference, 'username' => $username];
}

$nombresEquipo = static fn (int $id): ?string => match ($id) { 1 => 'router-1', 2 => 'sw-1', 3 => 'ap-1', default => null };
$todosAutorizados = static fn (?string $u): bool => $u !== null;

caso('ingesta: idempotencia y N equipos', static function (string $dir) use ($nombresEquipo, $todosAutorizados): void {
    $a = new Almacen($dir, static fn (): string => '2026-12-03 08:20:00');
    $ing = new Ingesta($a);
    $t = '2026-12-03 08:00:00';
    $rows = [
        fila(1, 1, $t, '[APERTURA] sin enlace', 'NUEVO', 'operador'),
        fila(2, 2, $t, '[APERTURA] sin enlace', 'NUEVO', 'operador'),
        fila(3, 3, $t, '[APERTURA] sin enlace', 'NUEVO', 'operador'),
    ];
    $r = $ing->procesar($rows, $nombresEquipo, $todosAutorizados);
    igual(1, $r['nuevas']);
    igual(2, $r['unidas']);
    igual([], $r['rechazadas']);
    igual(['INC-2026-001', 'INC-2026-001', 'INC-2026-001'], array_values($r['asignaciones']));
    igual([1, 2, 3], array_keys($r['asignaciones']));
    igual(['INC-2026-001'], $r['codigos']);

    $inc = $a->leer('INC-2026-001');
    igual(1, count($inc['entradas']), 'una entrada para N equipos');
    $e = $inc['entradas'][0];
    igual('apertura', $e['accion']);
    igual(null, $e['clave']);
    igual('api', $e['origen']);
    igual('2026-12-03 08:20:00', $e['registrada']);
    igual([['id' => 1, 'nombre' => 'router-1'], ['id' => 2, 'nombre' => 'sw-1'], ['id' => 3, 'nombre' => 'ap-1']], $e['equipos']);
    igual([1, 2, 3], $e['eventos']);
    igual(['abiertos' => 1, 'total' => 1], $a->resumen());

    $antes = $inc;
    $r2 = $ing->procesar($rows, $nombresEquipo, $todosAutorizados);
    igual(0, $r2['nuevas'], 'reprocesar no crea');
    igual(0, $r2['unidas'], 'reprocesar no une');
    igual([], $r2['rechazadas']);
    // la fila sigue diciendo NUEVO: se repite la asignación para completar un `reference` que no llegó a escribirse
    igual(['INC-2026-001'], array_values(array_unique($r2['asignaciones'])), 'misma asignación, sin cambios en el almacén');
    igual([], $r2['codigos']);
    igual($antes, $a->leer('INC-2026-001'), 'reprocesar no cambia el incidente');
});

caso('ingesta: mismo envio NUEVO partido en dos lotes', static function (string $dir) use ($nombresEquipo, $todosAutorizados): void {
    $a = new Almacen($dir);
    $ing = new Ingesta($a);
    $t = '2026-12-03 08:00:00';

    $r1 = $ing->procesar([fila(10, 1, $t, '[APERTURA] corte total', 'NUEVO', 'api')], $nombresEquipo, $todosAutorizados);
    igual(1, $r1['nuevas']);
    igual('INC-2026-001', $r1['asignaciones'][10]);
    $r2 = $ing->procesar([fila(11, 2, $t, '[APERTURA] corte total', 'NUEVO', 'api')], $nombresEquipo, $todosAutorizados);
    igual(0, $r2['nuevas'], 'el segundo lote no reserva otro código');
    igual(1, $r2['unidas']);
    igual('INC-2026-001', $r2['asignaciones'][11]);
    igual(['INC-2026-001'], $r2['codigos']);
    igual(1, count($a->codigos()));
    $inc = $a->leer('INC-2026-001');
    igual(1, count($inc['entradas']));
    igual([1, 2], array_column($inc['entradas'][0]['equipos'], 'id'));
    igual([10, 11], $inc['entradas'][0]['eventos']);

    $t2 = '2026-12-04 09:00:00';
    $msg = '[APERTURA #clave-abc] otro corte';
    $r3 = $ing->procesar([fila(20, 1, $t2, $msg, '', 'api')], $nombresEquipo, $todosAutorizados);
    igual(1, $r3['nuevas']);
    $cod = $r3['asignaciones'][20];
    igual('INC-2026-002', $cod);
    $r4 = $ing->procesar([fila(21, 3, $t2, $msg, 'NUEVO', 'api')], $nombresEquipo, $todosAutorizados);
    igual(0, $r4['nuevas']);
    igual(1, $r4['unidas']);
    igual($cod, $r4['asignaciones'][21]);
    igual($cod, $a->codigoDeClave('clave-abc'));
    $inc2 = $a->leer($cod);
    igual(1, count($inc2['entradas']));
    igual([1, 3], array_column($inc2['entradas'][0]['equipos'], 'id'));
    igual('clave-abc', $inc2['entradas'][0]['clave']);
});

caso('ingesta: filas malas, usuario no autorizado, codigo borrado y NUEVO+nota', static function (string $dir) use ($nombresEquipo): void {
    $a = new Almacen($dir);
    $ing = new Ingesta($a);
    $soloAdmin = static fn (?string $u): bool => $u === 'admin';
    $t = '2026-12-03 08:00:00';
    $rows = [
        fila(5, 1, $t, '[APERTURA] bueno', 'NUEVO', 'admin'),
        'no soy una fila',
        ['device_id' => 1, 'datetime' => $t, 'message' => '[NOTA] sin evento', 'reference' => 'INC-2026-001', 'username' => 'admin'],
        fila(6, 999, $t, '[APERTURA] equipo nulo', 'NUEVO', 'admin'),
        fila(7, 1, '2026-02-30 10:00:00', '[APERTURA] fecha mala', 'NUEVO', 'admin'),
        fila(8, 1, $t, '[VOLAR] mensaje malo', 'NUEVO', 'admin'),
        fila(9, 1, $t, "[NOTA] \xFF", 'NUEVO', 'admin'),
        fila(10, 1, $t, '[NOTA] intruso', 'INC-2026-001', 'intruso'),
        fila(11, 1, $t, '[NOTA] no abre', 'NUEVO', 'admin'),
        fila(12, 1, $t, '[NOTA] huerfana', 'INC-2026-050', 'admin'),
        fila(13, 1, $t, '[NOTA] codigo malo', 'INC-2026-1', 'admin'),
        fila(14, 1, $t, '[NOTA] codigo lejano', 'INC-2026-500', 'admin'),
        fila(15, 2, '2026-12-04 08:00:00', '[APERTURA] otro', 'INC-2026-002', 'admin'),
    ];
    $r = $ing->procesar($rows, $nombresEquipo, $soloAdmin);
    igual(2, $r['nuevas'], 'las filas buenas se procesan igual');
    igual(0, $r['unidas']);
    igual(11, count($r['rechazadas']), 'todas las malas se rechazan sin lanzar');
    igual([5 => 'INC-2026-001'], $r['asignaciones']);
    afirmar(in_array('INC-2026-001', $r['codigos'], true) && in_array('INC-2026-002', $r['codigos'], true));
    $motivos = array_column($r['rechazadas'], 'motivo');
    foreach (['malformada', 'event_id', 'equipo', 'fecha', 'mensaje', 'usuario', 'nuevo_sin_apertura', 'inexistente', 'codigo'] as $esperado) {
        afirmar(in_array($esperado, $motivos, true), "motivo {$esperado}");
    }
    igual(2, count($a->codigos()));
    igual(1, count($a->leer('INC-2026-001')['entradas']));
    igual(1, count($a->leer('INC-2026-002')['entradas']));

    $a->agregar('INC-2026-003', entrada('2026-12-01 08:00:00', 'apertura', 'para borrar'));
    $a->borrar('INC-2026-003');
    $r = $ing->procesar([fila(30, 1, $t, '[NOTA] sobre borrado', 'INC-2026-003', 'admin')], $nombresEquipo, $soloAdmin);
    igual(0, $r['nuevas']);
    igual(0, $r['unidas']);
    igual([], $r['rechazadas'], 'código borrado se ignora en silencio');
    igual([], $r['asignaciones']);
    igual([], $r['codigos']);
    igual(null, $a->leer('INC-2026-003'));

    $antes = $a->leer('INC-2026-001');
    $r = $ing->procesar([fila(5, 2, '2026-12-09 09:00:00', '[NOTA] otro texto', 'INC-2026-001', 'admin')], $nombresEquipo, $soloAdmin);
    igual(0, $r['nuevas']);
    igual(0, $r['unidas']);
    igual($antes, $a->leer('INC-2026-001'), 'event_id ya conocido se ignora aunque cambie la fila');
});

caso('alertas: reapertura y equipo nuevo no pierden lo congelado', static function (string $dir): void {
    $a = new Almacen($dir);
    $al = static fn (int $id, string $h) => ['id' => $id, 'time' => "2026-12-01 {$h}:00", 'device_id' => 1, 'device' => 'd', 'rule' => 'r', 'state' => 'disparada'];
    $ap = entrada('2026-12-01 08:00:00', 'apertura', 'uno');
    $ap['equipos'] = [['id' => 1, 'nombre' => 'a']];
    $a->agregar('INC-2026-001', $ap);
    $a->congelarAlertas('INC-2026-001', [$al(5, '08:10'), $al(4, '08:05')]);
    afirmar($a->indice()['INC-2026-001']['alertas_congeladas']);
    $n = entrada('2026-12-01 09:00:00', 'nota', 'mismo equipo');
    $n['equipos'] = [['id' => 1, 'nombre' => 'a']];
    $a->agregar('INC-2026-001', $n);
    afirmar($a->indice()['INC-2026-001']['alertas_congeladas'], 'una nota sobre el mismo equipo no las vence');
    $n = entrada('2026-12-01 09:30:00', 'nota', 'otro equipo');
    $n['equipos'] = [['id' => 2, 'nombre' => 'b']];
    $a->agregar('INC-2026-001', $n);
    afirmar(! $a->indice()['INC-2026-001']['alertas_congeladas'], 'un equipo nuevo obliga a recongelar');
    $a->congelarAlertas('INC-2026-001', [$al(6, '08:07')]);
    igual([4, 6, 5], array_column($a->leer('INC-2026-001')['alertas']['lista'], 'id'), 'se suman en orden');
    $a->agregar('INC-2026-001', entrada('2026-12-02 08:00:00', 'apertura', 'reabre'));
    afirmar(! $a->indice()['INC-2026-001']['alertas_congeladas']);
    igual(3, count($a->leer('INC-2026-001')['alertas']['lista']));
});

caso('ingesta: la copia en el eventlog de una entrada con clave no se duplica', static function (string $dir) use ($nombresEquipo, $todosAutorizados): void {
    $a = new Almacen($dir);
    $e = ['fecha' => '2026-12-01 08:00:00', 'accion' => 'apertura', 'causa' => null, 'texto' => 'corte', 'usuario' => 'u', 'origen' => 'web', 'clave' => 'abcdef12', 'equipos' => [['id' => 1, 'nombre' => 'a']], 'eventos' => []];
    $a->agregar('INC-2026-001', $e);
    $r = (new Ingesta($a))->procesar([fila(9, 1, '2026-12-01 08:00:00', '[APERTURA] corte', 'INC-2026-001', 'u')], $nombresEquipo, $todosAutorizados);
    igual([0, 1], [$r['nuevas'], $r['unidas']]);
    igual([9], $a->leer('INC-2026-001')['entradas'][0]['eventos']);
});

caso('ingesta: laxo, rescate y union con eventlog vivo', static function (string $dir): void {
    $a = new Almacen($dir);
    $ing = new Ingesta($a);
    $nombres = static fn (int $id): ?string => match ($id) { 1 => 'router-1', 2 => 'sw-1', default => null };
    $ok = static fn (?string $u): bool => true;

    $r = $ing->procesar([fila(1, 1, '2026-11-01 10:00:00', '[NOTA] rescate sin apertura', 'INC-2026-005', 'importador')], $nombres, $ok, 'rescate', true);
    igual(1, $r['nuevas']);
    igual([], $r['rechazadas']);
    $inc = $a->leer('INC-2026-005');
    igual('rescate', $inc['entradas'][0]['origen']);
    igual('abierto', Modelo::derivar($inc)['estado']);

    $r = $ing->procesar([fila(2, 1, '2026-11-02 10:00:00', '[CIERRE · causa: fibra] cierre rescatado', 'INC-2026-006', 'importador')], $nombres, $ok, 'rescate', true);
    igual(1, $r['nuevas']);
    $inc = $a->leer('INC-2026-006');
    igual('Fibra / enlace', $inc['entradas'][0]['causa']);
    igual('cerrado', Modelo::derivar($inc)['estado']);

    $r = $ing->procesar([fila(3, 1, '2026-11-03 10:00:00', '[NOTA] huerfana', 'INC-2026-007', 'importador')], $nombres, $ok, 'api', false);
    igual(0, $r['nuevas']);
    igual('inexistente', $r['rechazadas'][0]['motivo']);

    $t = '2026-12-01 08:00:00';
    $r = $ing->procesar([fila(10, 1, $t, '[APERTURA] corte', 'NUEVO', 'operador')], $nombres, $ok);
    igual(1, $r['nuevas']);
    $codeLive = $r['asignaciones'][10];
    $r = $ing->procesar([fila(11, 2, $t, '[APERTURA] corte', $codeLive, 'operador')], $nombres, $ok, 'rescate', true);
    igual(0, $r['nuevas'], 'la unión con el eventlog vivo no crea otra entrada');
    igual(1, $r['unidas']);
    $e = $a->leer($codeLive)['entradas'][0];
    igual('api', $e['origen'], 'no cambia el origen');
    igual([1, 2], array_column($e['equipos'], 'id'));
    igual([10, 11], $e['eventos']);
});

caso('ingesta: texto largo entero, causa por clave y mensaje sin corchetes', static function (string $dir) use ($nombresEquipo, $todosAutorizados): void {
    $a = new Almacen($dir);
    $ing = new Ingesta($a);
    $t = '2026-12-03 08:00:00';
    $largo = str_repeat('á', 534);
    $r = $ing->procesar([fila(1, 1, $t, '[APERTURA] ' . $largo, 'NUEVO', 'u')], $nombresEquipo, $todosAutorizados);
    igual(1, $r['nuevas']);
    $e = $a->leer('INC-2026-001')['entradas'][0];
    igual(534, mb_strlen($e['texto'], 'UTF-8'), 'lo que ya está en el eventlog no se recorta');
    igual(534, mb_substr_count($e['texto'], 'á'));

    $r = $ing->procesar([fila(2, 1, '2026-12-03 09:00:00', '[CIERRE · causa: energia] listo', 'INC-2026-001', 'u')], $nombresEquipo, $todosAutorizados);
    igual(1, $r['nuevas'], 'entrada nueva dentro del incidente existente');
    $e = $a->leer('INC-2026-001')['entradas'][1];
    igual('Energía', $e['causa'], 'causa por clave');
    igual('cierre', $e['accion']);

    $r = $ing->procesar([fila(3, 1, '2026-12-03 10:00:00', '[CIERRE · causa: desconocida] x', 'INC-2026-001', 'u')], $nombresEquipo, $todosAutorizados);
    igual('Sin clasificar', $a->leer('INC-2026-001')['entradas'][2]['causa']);

    $r = $ing->procesar([fila(4, 1, '2026-12-03 11:00:00', 'nota sin corchetes', 'INC-2026-001', 'u')], $nombresEquipo, $todosAutorizados);
    igual(1, $r['nuevas'], 'la nota sin corchetes es una entrada nueva');
    $e = $a->leer('INC-2026-001')['entradas'][3];
    igual('nota', $e['accion']);
    igual('nota sin corchetes', $e['texto']);
    igual(null, $e['causa']);
});

caso('almacen: bloqueo reentrante y sin espera', static function (string $dir): void {
    $a = new Almacen($dir);
    $b = new Almacen($dir);
    $r = $a->conBloqueo(function () use ($a, $b): array {
        $interno = $a->conBloqueo(fn (): string => 'interno');
        $ocupado = $b->conBloqueo(fn (): string => 'no se ejecuta', false);

        return [$interno, $ocupado];
    });
    igual(['interno', null], $r);
    igual('libre', $b->conBloqueo(fn (): string => 'libre', false));
    afirmar(is_file("{$dir}/.lock"));
});

// ---------------------------------------------------------------- concurrencia y rendimiento

function lanzarProcesos(array $lanzamientos): array
{
    $procs = [];
    foreach ($lanzamientos as $i => $args) {
        $cmd = array_merge([PHP_BINARY, __DIR__ . '/trabajador.php'], $args);
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($proc)) {
            throw new RuntimeException('proc_open falló');
        }
        fclose($pipes[0]);
        $procs[$i] = [$proc, $pipes];
    }
    $out = [];
    foreach ($procs as $i => [$proc, $pipes]) {
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $out[$i] = ['salida' => trim((string) $stdout), 'error' => trim((string) $stderr), 'codigo' => $code];
    }

    return $out;
}

caso('concurrencia: 8 procesos reservan y agregan 25 cada uno', static function (string $dir): void {
    $lanz = [];
    for ($w = 0; $w < 8; $w++) {
        $lanz[] = [$dir, 'reservar', (string) $w, '25'];
    }
    $res = lanzarProcesos($lanz);
    foreach ($res as $w => $r) {
        igual(0, $r['codigo'], "worker {$w}: {$r['error']}");
        igual('', $r['error'], "worker {$w} escribió en stderr");
    }
    $a = new Almacen($dir);
    $codigos = $a->codigos();
    igual(200, count($codigos), 'cero pérdidas: 200 incidentes');
    igual(200, count(array_unique($codigos)), '200 códigos distintos');
    igual(200, count($a->indice()));
    igual(['abiertos' => 200, 'total' => 200], $a->resumen());
    igual(200, (int) ($a->estado()['contador'][2026] ?? -1));
    $eventos = [];
    foreach ($codigos as $c) {
        $raw = (string) file_get_contents("{$dir}/incidentes/{$c}.json");
        $data = json_decode($raw, true);
        igual(JSON_ERROR_NONE, json_last_error(), "JSON válido en {$c}");
        afirmar(is_array($data));
        igual(1, count($data['entradas']));
        igual(1, count($data['entradas'][0]['eventos']));
        $eventos[] = $data['entradas'][0]['eventos'][0];
    }
    igual(200, count(array_unique($eventos)), 'los 200 eventos están presentes una vez');
    foreach (['estado.json', 'estado.json.bak', 'indice.json', 'resumen.json'] as $f) {
        $raw = (string) file_get_contents("{$dir}/{$f}");
        json_decode($raw, true);
        igual(JSON_ERROR_NONE, json_last_error(), "{$f} es JSON válido");
    }
    igual([], glob("{$dir}/incidentes/.*.tmp.*") ?: [], 'sin temporales huérfanos');
});

caso('concurrencia: 8 procesos agregan entradas al mismo incidente', static function (string $dir): void {
    $a = new Almacen($dir);
    $a->agregar('INC-2026-001', entrada('2026-12-03 08:00:00', 'apertura', 'inicial', ['id' => '0000000000000001', 'eventos' => [777777]]));
    $lanz = [];
    for ($w = 0; $w < 8; $w++) {
        $lanz[] = [$dir, 'mismo', (string) $w, '25', 'INC-2026-001'];
    }
    $res = lanzarProcesos($lanz);
    foreach ($res as $w => $r) {
        igual(0, $r['codigo'], "worker {$w}: {$r['error']}");
        igual('', $r['error'], "worker {$w} escribió en stderr");
    }
    $inc = $a->leer('INC-2026-001');
    afirmar(is_array($inc));
    igual(201, count($inc['entradas']), '1 inicial + 200 concurrentes');
    igual(201, count(array_unique(array_column($inc['entradas'], 'id'))), 'ids únicos');
    $textos = array_column($inc['entradas'], 'texto');
    foreach (range(0, 7) as $w) {
        foreach (range(0, 24) as $i) {
            afirmar(in_array("entrada w{$w} i{$i}", $textos, true), "falta entrada w{$w} i{$i}");
        }
    }
    igual(201, $inc['rev']);
    $eventos = [];
    foreach ($inc['entradas'] as $e) {
        foreach ($e['eventos'] as $ev) {
            $eventos[] = $ev;
        }
    }
    igual(201, count(array_unique($eventos)), 'todos los eventos presentes');
    $idx = $a->indice();
    igual(201, $idx['INC-2026-001']['n_entradas'], 'el índice quedó al día');
    igual(['abiertos' => 1, 'total' => 1], $a->resumen());
});

caso('rendimiento: 1000 incidentes de 10 entradas', static function (string $dir): void {
    @mkdir("{$dir}/incidentes", 0775, true);
    $base = (int) strtotime('2026-01-01 00:00:00');
    for ($i = 1; $i <= 1000; $i++) {
        $codigo = sprintf('INC-2026-%03d', $i);
        $t0 = $base + $i * 3600;
        $entradas = [];
        for ($k = 0; $k < 10; $k++) {
            $fecha = date('Y-m-d H:i:s', $t0 + $k * 60);
            $accion = $k === 0 ? 'apertura' : (($k === 9 && $i % 2 === 1) ? 'cierre' : 'nota');
            $entradas[] = [
                'id' => sprintf('%016x', $i * 100 + $k),
                'fecha' => $fecha,
                'accion' => $accion,
                'causa' => $accion === 'cierre' ? 'Energía' : null,
                'texto' => $k === 0 ? "incidente {$i}" : "entrada {$k}",
                'usuario' => 'op',
                'origen' => 'web',
                'clave' => null,
                'equipos' => [['id' => $i, 'nombre' => "equipo-{$i}"]],
                'eventos' => [$i * 100 + $k],
                'registrada' => $fecha,
            ];
        }
        $inc = ['esquema' => 1, 'codigo' => $codigo, 'rev' => 10, 'entradas' => $entradas, 'alertas' => null];
        file_put_contents("{$dir}/incidentes/{$codigo}.json", json_encode($inc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    $a = new Almacen($dir);
    $m = microtime(true);
    $a->regenerarIndice();
    $msRegen = (microtime(true) - $m) * 1000;

    $m = microtime(true);
    $res = $a->resumen();
    $msResumen = (microtime(true) - $m) * 1000;
    igual(['abiertos' => 500, 'total' => 1000], $res);

    $m = microtime(true);
    $idx = $a->indice();
    $msIndice = (microtime(true) - $m) * 1000;
    igual(1000, count($idx));
    igual(false, $idx['INC-2026-001']['alertas_congeladas']);
    afirmar(! array_key_exists('entradas', $idx['INC-2026-001']));

    $nueva = entrada('2026-12-03 08:00:00', 'nota', 'agregada al vuelo', ['id' => 'aaaaaaaaaaaaaaaa', 'eventos' => [999999]]);
    $m = microtime(true);
    $r = $a->agregar('INC-2026-001', $nueva);
    $msAgregar = (microtime(true) - $m) * 1000;
    afirmar($r['nueva']);
    igual(11, count($a->leer('INC-2026-001')['entradas']));

    file_put_contents("{$dir}/incidentes/INC-2026-500.json", '{"roto":');
    $otra = entrada('2026-12-03 08:05:00', 'nota', 'otra al vuelo', ['id' => 'bbbbbbbbbbbbbbbb', 'eventos' => [999998]]);
    $m = microtime(true);
    $r2 = $a->agregar('INC-2026-001', $otra);
    $msAgregar2 = (microtime(true) - $m) * 1000;
    afirmar($r2['nueva']);
    $crudo = json_decode((string) file_get_contents("{$dir}/indice.json"), true);
    afirmar(is_array($crudo) && isset($crudo['INC-2026-500']), 'agregar no regenera el índice releyendo los 1000 archivos');
    echo sprintf("  ms: regenerarIndice=%.2f resumen=%.2f indice=%.2f agregar=%.2f agregar2=%.2f\n",
        $msRegen, $msResumen, $msIndice, $msAgregar, $msAgregar2);
});

// ---------------------------------------------------------------- ejecución

$filtro = $argv[1] ?? '';
$hechos = 0;
$fallos = 0;
foreach ($casos as $nombre => $fn) {
    if ($filtro !== '' && stripos($nombre, $filtro) === false) {
        continue;
    }
    $hechos++;
    $dir = directorioTemporal();
    try {
        $fn($dir);
        echo "ok    {$nombre}\n";
    } catch (Throwable $e) {
        $fallos++;
        echo "FALLA {$nombre}: {$e->getMessage()} [{$e->getFile()}:{$e->getLine()}]\n";
    } finally {
        borrarArbol($dir);
    }
}
echo "\n{$hechos} caso(s), {$fallos} falla(s)\n";
exit($fallos === 0 ? 0 : 1);
