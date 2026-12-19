<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

namespace App\Plugins\Bitacora\Support;

/**
 * Almacén en archivos de la Bitácora: un JSON por incidente en incidentes/,
 * derivados indice.json y resumen.json, y estado.json (+ .bak).
 * Escritura atómica (temporal + rename) siempre bajo un flock exclusivo reentrante.
 */
class Almacen
{
    private string $raiz;

    private string $dirInc;

    /** @var callable|null */
    private $reloj;

    /** @var resource|null */
    private $lock = null;

    private int $lockDepth = 0;

    public function __construct(string $raiz, ?callable $reloj = null)
    {
        $this->raiz = rtrim($raiz, '/');
        if ($this->raiz === '') {
            $this->raiz = '/';
        }
        $this->dirInc = $this->raiz . '/incidentes';
        $this->reloj = $reloj;
        if (! is_dir($this->dirInc) && ! @mkdir($this->dirInc, 0775, true) && ! is_dir($this->dirInc)) {
            throw new AlmacenException("No se pudo crear el directorio {$this->dirInc}");
        }
    }

    public function conBloqueo(callable $f, bool $esperar = true): mixed
    {
        if ($this->lockDepth > 0) {
            $this->lockDepth++;
            try {
                return $f();
            } finally {
                $this->lockDepth--;
            }
        }
        $ruta = $this->raiz . '/.lock';
        $fh = @fopen($ruta, 'c+');
        if ($fh === false) {
            throw new AlmacenException("No se pudo abrir el lock {$ruta}");
        }
        $ops = LOCK_EX | ($esperar ? 0 : LOCK_NB);
        if (! flock($fh, $ops)) {
            fclose($fh);
            if (! $esperar) {
                return null;
            }
            throw new AlmacenException('No se pudo bloquear el almacén');
        }
        $this->lock = $fh;
        $this->lockDepth = 1;
        try {
            return $f();
        } finally {
            $this->lockDepth = 0;
            $this->lock = null;
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    public function leer(string $codigo): ?array
    {
        $this->validarCodigo($codigo);

        return $this->leerPorRuta($this->rutaIncidente($codigo));
    }

    public function codigos(): array
    {
        $out = [];
        foreach ($this->archivos() as $codigo => $ruta) {
            if ($this->leerPorRuta($ruta) !== null) {
                $out[] = $codigo;
            }
        }
        sort($out);

        return $out;
    }

    public function corruptos(): array
    {
        $out = [];
        foreach ($this->archivos() as $codigo => $ruta) {
            if ($this->leerPorRuta($ruta) === null) {
                $out[] = $codigo;
            }
        }
        sort($out);

        return $out;
    }

    /**
     * Agrega una entrada. Si el id ya existe, une equipos y eventos sin cambiar el origen.
     *
     * @return array{nueva:bool,cambio:bool,entrada:array}
     */
    public function agregar(string $codigo, array $entrada): array
    {
        $this->validarCodigo($codigo);

        return $this->conBloqueo(function () use ($codigo, $entrada): array {
            $ruta = $this->rutaIncidente($codigo);
            $inc = null;
            if (is_file($ruta)) {
                $inc = $this->leerPorRuta($ruta);
                if ($inc === null) {
                    throw new AlmacenException("Incidente corrupto: {$codigo}");
                }
            }
            if ($inc === null) {
                $inc = ['esquema' => 1, 'codigo' => $codigo, 'rev' => 0, 'entradas' => [], 'alertas' => null];
            }
            if (! isset($inc['entradas']) || ! is_array($inc['entradas'])) {
                $inc['entradas'] = [];
            }
            $id = isset($entrada['id']) && $entrada['id'] !== '' ? (string) $entrada['id'] : Modelo::idEntrada($codigo, $entrada);
            $entrada['id'] = $id;
            if (! isset($entrada['registrada']) || $entrada['registrada'] === '') {
                $entrada['registrada'] = $this->ahora();
            }
            if (! isset($entrada['equipos']) || ! is_array($entrada['equipos'])) {
                $entrada['equipos'] = [];
            }
            if (! isset($entrada['eventos']) || ! is_array($entrada['eventos'])) {
                $entrada['eventos'] = [];
            }

            $pos = null;
            foreach ($inc['entradas'] as $k => $e) {
                if (is_array($e) && ($e['id'] ?? null) === $id) {
                    $pos = $k;
                    break;
                }
            }
            if ($pos === null) {
                $this->vencerAlertas($inc, $entrada);
                $inc['entradas'][] = $entrada;
                $inc['rev'] = (int) ($inc['rev'] ?? 0) + 1;
                $inc['esquema'] = $inc['esquema'] ?? 1;
                $this->guardarIncidente($codigo, $inc);
                $this->actualizarDerivados($codigo, $inc);

                return ['nueva' => true, 'cambio' => true, 'entrada' => $entrada];
            }

            $e = $inc['entradas'][$pos];
            $cambio = false;
            $equipos = isset($e['equipos']) && is_array($e['equipos']) ? $e['equipos'] : [];
            $vistos = [];
            foreach ($equipos as $i => $eq) {
                if (! is_array($eq) || ! array_key_exists('id', $eq)) {
                    continue;
                }
                $clave = (string) $eq['id'];
                $vistos[$clave] = $i;
            }
            foreach ($entrada['equipos'] as $eq) {
                if (! is_array($eq) || ! array_key_exists('id', $eq)) {
                    continue;
                }
                $clave = (string) $eq['id'];
                if (array_key_exists($clave, $vistos)) {
                    $j = $vistos[$clave];
                    $nombre = isset($eq['nombre']) ? (string) $eq['nombre'] : null;
                    if ($nombre !== null && ($equipos[$j]['nombre'] ?? null) !== $nombre) {
                        $equipos[$j]['nombre'] = $nombre;
                        $cambio = true;
                    }
                } else {
                    $vistos[$clave] = count($equipos);
                    $equipos[] = $eq;
                    $cambio = true;
                }
            }
            $eventos = isset($e['eventos']) && is_array($e['eventos']) ? $e['eventos'] : [];
            $evVistos = [];
            foreach ($eventos as $ev) {
                $evVistos[(string) $ev] = true;
            }
            foreach ($entrada['eventos'] as $ev) {
                if (isset($evVistos[(string) $ev])) {
                    continue;
                }
                $evVistos[(string) $ev] = true;
                $eventos[] = $ev;
                $cambio = true;
            }
            if ($cambio) {
                $this->vencerAlertas($inc, ['equipos' => $equipos]);
                $e['equipos'] = $equipos;
                $e['eventos'] = $eventos;
                $inc['entradas'][$pos] = $e;
                $inc['rev'] = (int) ($inc['rev'] ?? 0) + 1;
                $this->guardarIncidente($codigo, $inc);
                $this->actualizarDerivados($codigo, $inc);
            }

            return ['nueva' => false, 'cambio' => $cambio, 'entrada' => $e];
        });
    }

    public function adjuntarEventos(string $codigo, string $idEntrada, array $eventIds): void
    {
        $this->validarCodigo($codigo);
        $this->conBloqueo(function () use ($codigo, $idEntrada, $eventIds): void {
            $ruta = $this->rutaIncidente($codigo);
            $inc = $this->leerPorRuta($ruta);
            if ($inc === null) {
                if (is_file($ruta)) {
                    throw new AlmacenException("Incidente corrupto: {$codigo}");
                }

                return;
            }
            foreach ($inc['entradas'] as $k => $e) {
                if (! is_array($e) || ($e['id'] ?? null) !== $idEntrada) {
                    continue;
                }
                $eventos = isset($e['eventos']) && is_array($e['eventos']) ? $e['eventos'] : [];
                $vistos = [];
                foreach ($eventos as $ev) {
                    $vistos[(string) $ev] = true;
                }
                $cambio = false;
                foreach ($eventIds as $ev) {
                    if (isset($vistos[(string) $ev])) {
                        continue;
                    }
                    $vistos[(string) $ev] = true;
                    $eventos[] = $ev;
                    $cambio = true;
                }
                if ($cambio) {
                    $inc['entradas'][$k]['eventos'] = $eventos;
                    $inc['rev'] = (int) ($inc['rev'] ?? 0) + 1;
                    $this->guardarIncidente($codigo, $inc);
                    $this->actualizarDerivados($codigo, $inc);
                }

                return;
            }
        });
    }

    public function congelarAlertas(string $codigo, array $lista): void
    {
        $this->validarCodigo($codigo);
        $this->conBloqueo(function () use ($codigo, $lista): void {
            $ruta = $this->rutaIncidente($codigo);
            $inc = $this->leerPorRuta($ruta);
            if ($inc === null) {
                if (is_file($ruta)) {
                    throw new AlmacenException("Incidente corrupto: {$codigo}");
                }

                return;
            }
            // se suman a las que ya estaban: el alert_log pudo haberse purgado desde entonces
            $porId = array_column($inc['alertas']['lista'] ?? [], null, 'id') + array_column($lista, null, 'id');
            usort($porId, fn ($x, $y) => [$x['time'], $x['id']] <=> [$y['time'], $y['id']]);
            $inc['alertas'] = ['congeladas' => $this->ahora(), 'vigente' => true, 'lista' => $porId];
            $inc['rev'] = (int) ($inc['rev'] ?? 0) + 1;
            $this->guardarIncidente($codigo, $inc);
            $this->actualizarDerivados($codigo, $inc);
        });
    }

    /** Suma alertas que nombraron el incidente en su Ack; no cambia si está congelado. Escribe solo si hay algo nuevo. */
    public function asociarAlertas(string $codigo, array $lista): bool
    {
        $this->validarCodigo($codigo);

        return (bool) $this->conBloqueo(function () use ($codigo, $lista): bool {
            $inc = $this->leerPorRuta($this->rutaIncidente($codigo));
            if ($inc === null) {
                return false;
            }
            $porId = array_column($inc['alertas']['lista'] ?? [], null, 'id');
            $nuevas = array_filter($lista, fn ($a) => empty($porId[$a['id']]['por_codigo']));
            if ($nuevas === []) {
                return false;
            }
            $porId = array_column($nuevas, null, 'id') + $porId;
            usort($porId, fn ($x, $y) => [$x['time'], $x['id']] <=> [$y['time'], $y['id']]);
            $inc['alertas'] = ['lista' => $porId] + ($inc['alertas'] ?? ['congeladas' => null, 'vigente' => false]);
            $inc['rev'] = (int) ($inc['rev'] ?? 0) + 1;
            $this->guardarIncidente($codigo, $inc);
            $this->actualizarDerivados($codigo, $inc);

            return true;
        });
    }

    public function proximoCodigo(int $anio): string
    {
        $estado = $this->cargarEstado();

        return sprintf('INC-%04d-%03d', $anio, $this->maxConocido($anio, $estado) + 1);
    }

    public function reservarCodigo(int $anio): string
    {
        return $this->conBloqueo(function () use ($anio): string {
            $estado = $this->cargarEstado();
            $n = $this->maxConocido($anio, $estado) + 1;
            $estado['contador'][$anio] = max((int) ($estado['contador'][$anio] ?? 0), $n);
            $this->guardarEstado($estado);

            return sprintf('INC-%04d-%03d', $anio, $n);
        });
    }

    public function codigoAceptable(string $codigo): bool
    {
        if (! preg_match('/^INC-(\d{4})-(\d{3,5})$/', $codigo, $m)) {
            return false;
        }
        $estado = $this->cargarEstado();
        if (in_array($codigo, $estado['borrados'], true)) {
            return false;
        }
        $anio = (int) $m[1];
        $numero = (int) $m[2];

        return $numero <= $this->maxConocido($anio, $estado) + 100;
    }

    public function indice(): array
    {
        $indice = $this->leerIndiceCrudo();
        if ($indice !== null) {
            // se comparan nombres, no contenidos: alguien pudo copiar o quitar archivos a mano
            $archivos = $this->archivos();
            $sobran = array_diff_key($indice, $archivos);
            $faltan = array_filter(array_diff_key($archivos, $indice), fn ($ruta) => $this->leerPorRuta($ruta) !== null);
            if ($sobran !== [] || $faltan !== []) {
                $indice = null;
            }
        }
        if ($indice === null) {
            $this->regenerarIndice();
            $indice = $this->leerIndiceCrudo();
            if ($indice === null) {
                return [];
            }
        }

        return $this->ordenarIndice($indice);
    }

    public function resumen(): array
    {
        $ruta = $this->raiz . '/resumen.json';
        $data = $this->leerJson($ruta);
        if (is_array($data) && isset($data['abiertos'], $data['total']) && is_numeric($data['abiertos']) && is_numeric($data['total'])) {
            return ['abiertos' => (int) $data['abiertos'], 'total' => (int) $data['total']];
        }
        $this->regenerarIndice();
        $data = $this->leerJson($ruta);
        if (is_array($data) && isset($data['abiertos'], $data['total']) && is_numeric($data['abiertos']) && is_numeric($data['total'])) {
            return ['abiertos' => (int) $data['abiertos'], 'total' => (int) $data['total']];
        }

        return ['abiertos' => 0, 'total' => 0];
    }

    public function regenerarIndice(): void
    {
        $this->conBloqueo(function (): void {
            $indice = [];
            foreach ($this->archivos() as $codigo => $ruta) {
                $inc = $this->leerPorRuta($ruta);
                if ($inc === null) {
                    continue;
                }
                $indice[$codigo] = $this->elementoIndice($inc);
            }
            $indice = $this->ordenarIndice($indice);
            $this->guardarIndice($indice);
            $this->guardarResumenDesdeIndice($indice);
        });
    }

    public function estado(): array
    {
        return $this->cargarEstado();
    }

    public function guardarCursor(int $id): void
    {
        $this->conBloqueo(function () use ($id): void {
            $estado = $this->cargarEstado();
            if ($estado['cursor'] === $id && is_file($this->raiz . '/estado.json')) {
                return;
            }
            $estado['cursor'] = $id;
            $this->guardarEstado($estado);
        });
    }

    public function anotarRechazos(array $rechazos): void
    {
        if ($rechazos === []) {
            return;
        }
        $this->conBloqueo(function () use ($rechazos): void {
            $estado = $this->cargarEstado();
            $vistos = [];
            foreach ($estado['rechazados'] as $r) {
                if (is_array($r) && isset($r['event_id']) && $r['event_id'] !== null) {
                    $vistos[(string) $r['event_id']] = true;
                }
            }
            $cambio = false;
            foreach ($rechazos as $r) {
                if (! is_array($r)) {
                    continue;
                }
                if (isset($r['event_id']) && $r['event_id'] !== null) {
                    $clave = (string) $r['event_id'];
                    if (isset($vistos[$clave])) {
                        continue;
                    }
                    $vistos[$clave] = true;
                }
                $estado['rechazados'][] = $r;
                $cambio = true;
            }
            if (! $cambio) {
                return;
            }
            if (count($estado['rechazados']) > 200) {
                $estado['rechazados'] = array_slice($estado['rechazados'], -200);
            }
            $this->guardarEstado($estado);
        });
    }

    public function borrar(string $codigo): array
    {
        $this->validarCodigo($codigo);

        return $this->conBloqueo(function () use ($codigo): array {
            $ruta = $this->rutaIncidente($codigo);
            $inc = $this->leerPorRuta($ruta);
            if ($inc === null) {
                if (is_file($ruta)) {
                    throw new AlmacenException("Incidente corrupto: {$codigo}");
                }
                throw new AlmacenException("No existe el incidente {$codigo}");
            }
            if (! @unlink($ruta)) {
                throw new AlmacenException("No se pudo borrar {$codigo}");
            }
            $estado = $this->cargarEstado();
            if (! in_array($codigo, $estado['borrados'], true)) {
                $estado['borrados'][] = $codigo;
            }
            $this->guardarEstado($estado);

            $indice = $this->leerIndiceCrudo();
            if ($indice === null) {
                $this->regenerarIndice();
            } else {
                unset($indice[$codigo]);
                $indice = $this->ordenarIndice($indice);
                $this->guardarIndice($indice);
                $this->guardarResumenDesdeIndice($indice);
            }

            return $inc;
        });
    }

    public function codigoDeClave(string $clave): ?string
    {
        $estado = $this->cargarEstado();
        $codigo = $estado['claves'][$clave] ?? null;

        return is_string($codigo) && $codigo !== '' ? $codigo : null;
    }

    public function registrarClave(string $clave, string $codigo): void
    {
        $this->conBloqueo(function () use ($clave, $codigo): void {
            $estado = $this->cargarEstado();
            $claves = $estado['claves'];
            unset($claves[$clave]);
            $claves[$clave] = $codigo;
            if (count($claves) > 500) {
                $claves = array_slice($claves, -500, null, true);
            }
            $estado['claves'] = $claves;
            $this->guardarEstado($estado);
        });
    }

    // ------------------------------------------------------------ internos

    private function ahora(): string
    {
        if ($this->reloj !== null) {
            $v = ($this->reloj)();
            if (is_int($v) || is_float($v)) {
                return date('Y-m-d H:i:s', (int) $v);
            }
            if (is_string($v) && $v !== '') {
                return $v;
            }
        }

        return date('Y-m-d H:i:s');
    }

    private function validarCodigo(string $codigo): void
    {
        if (! preg_match(Modelo::CODE_RE, $codigo)) {
            throw new AlmacenException("Código inválido: {$codigo}");
        }
    }

    private function rutaIncidente(string $codigo): string
    {
        return $this->dirInc . '/' . $codigo . '.json';
    }

    private function leerJson(string $ruta): mixed
    {
        if (! is_file($ruta)) {
            return null;
        }
        $raw = @file_get_contents($ruta);
        if ($raw === false || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);

        return json_last_error() === JSON_ERROR_NONE ? $data : null;
    }

    private function leerPorRuta(string $ruta): ?array
    {
        $data = $this->leerJson($ruta);
        if (! is_array($data)) {
            return null;
        }
        if (! isset($data['codigo']) || ! is_string($data['codigo'])) {
            return null;
        }
        if (! isset($data['entradas']) || ! is_array($data['entradas'])) {
            return null;
        }

        return $data;
    }

    /** @return array<string,string> código => ruta */
    private function archivos(): array
    {
        $out = [];
        $items = @scandir($this->dirInc);
        if ($items === false) {
            return [];
        }
        foreach ($items as $f) {
            if (preg_match('/^(INC-\d{4}-\d{3,5})\.json$/', $f, $m)) {
                $ruta = $this->dirInc . '/' . $f;
                if (is_file($ruta)) {
                    $out[$m[1]] = $ruta;
                }
            }
        }
        ksort($out);

        return $out;
    }

    private function escribirAtomico(string $ruta, string $contenido): void
    {
        $dir = dirname($ruta);
        $tmp = $dir . '/.' . basename($ruta) . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
        // fsync antes del rename: un corte de luz no puede dejar el archivo vacío o a medias
        $fh = @fopen($tmp, 'x');
        $bien = $fh !== false && fwrite($fh, $contenido) === strlen($contenido) && fflush($fh) && fsync($fh);
        if ($fh !== false) {
            fclose($fh);
        }
        if (! $bien) {
            @unlink($tmp);
            throw new AlmacenException("No se pudo escribir {$ruta}");
        }
        if (! @rename($tmp, $ruta)) {
            @unlink($tmp);
            throw new AlmacenException("No se pudo renombrar {$ruta}");
        }
    }

    private function json(mixed $datos, bool $bonito = false): string
    {
        $opts = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        if ($bonito) {
            $opts |= JSON_PRETTY_PRINT;
        }
        $out = json_encode($datos, $opts);
        if ($out === false) {
            throw new AlmacenException('No se pudo serializar a JSON');
        }

        return $out . "\n";
    }

    private function guardarIncidente(string $codigo, array $incidente): void
    {
        $this->escribirAtomico($this->rutaIncidente($codigo), $this->json($incidente, true));
    }

    private function elementoIndice(array $incidente): array
    {
        $d = Modelo::derivar($incidente);
        unset($d['entradas']);
        $d['alertas_congeladas'] = $incidente['alertas']['vigente'] ?? false;
        $d['alertas_sin_recuperar'] = Modelo::sinRecuperar($incidente) !== [];

        return $d;
    }

    /** Una reapertura o un equipo nuevo obligan a volver a congelar, sin perder las alertas ya guardadas. */
    private function vencerAlertas(array &$inc, array $entrada): void
    {
        if ($inc['alertas'] === null) {
            return;
        }
        $antes = array_column(array_merge(...array_column($inc['entradas'], 'equipos')), 'id');
        if (($entrada['accion'] ?? null) === 'apertura' || array_diff(array_column($entrada['equipos'], 'id'), $antes) !== []) {
            $inc['alertas']['vigente'] = false;
        }
    }

    private function ordenarIndice(array $indice): array
    {
        uasort($indice, static function (array $a, array $b): int {
            $c = strcmp((string) ($b['abierto'] ?? ''), (string) ($a['abierto'] ?? ''));
            if ($c !== 0) {
                return $c;
            }

            return strcmp((string) ($b['codigo'] ?? ''), (string) ($a['codigo'] ?? ''));
        });

        return $indice;
    }

    private function leerIndiceCrudo(): ?array
    {
        $data = $this->leerJson($this->raiz . '/indice.json');
        if (! is_array($data)) {
            return null;
        }
        foreach ($data as $clave => $v) {
            if (! is_array($v) || ! isset($v['codigo']) || ! isset($v['estado'])) {
                return null;
            }
            if (! is_string($clave) && ! is_int($clave)) {
                return null;
            }
        }

        return $data;
    }

    private function guardarIndice(array $indice): void
    {
        $datos = $indice === [] ? new \stdClass() : $indice;
        $this->escribirAtomico($this->raiz . '/indice.json', $this->json($datos));
    }

    private function guardarResumenDesdeIndice(array $indice): void
    {
        $abiertos = 0;
        foreach ($indice as $e) {
            if (($e['estado'] ?? '') === 'abierto') {
                $abiertos++;
            }
        }
        $this->escribirAtomico($this->raiz . '/resumen.json', $this->json(['abiertos' => $abiertos, 'total' => count($indice)]));
    }

    private function actualizarDerivados(string $codigo, array $incidente): void
    {
        $indice = $this->leerIndiceCrudo();
        if ($indice === null) {
            $this->regenerarIndice();

            return;
        }
        $indice[$codigo] = $this->elementoIndice($incidente);
        $indice = $this->ordenarIndice($indice);
        $this->guardarIndice($indice);
        $this->guardarResumenDesdeIndice($indice);
    }

    private function estadoBase(): array
    {
        return ['esquema' => 1, 'contador' => [], 'cursor' => 0, 'borrados' => [], 'rechazados' => [], 'claves' => []];
    }

    private function normalizarEstado(array $e): array
    {
        $out = array_merge($this->estadoBase(), $e);
        foreach (['contador', 'borrados', 'rechazados', 'claves'] as $k) {
            if (! is_array($out[$k])) {
                $out[$k] = [];
            }
        }
        $out['cursor'] = (int) $out['cursor'];
        foreach ($out['contador'] as $anio => $n) {
            $out['contador'][$anio] = (int) $n;
        }

        return $out;
    }

    private function leerEstadoArchivo(string $ruta): ?array
    {
        $data = $this->leerJson($ruta);
        if (! is_array($data)) {
            return null;
        }
        foreach (['esquema', 'contador', 'cursor', 'borrados', 'rechazados', 'claves'] as $k) {
            if (array_key_exists($k, $data)) {
                return $data;
            }
        }

        return null;
    }

    private function reconstruirEstado(): array
    {
        $e = $this->estadoBase();
        foreach ($this->archivos() as $codigo => $ruta) {
            if (preg_match('/^INC-(\d{4})-(\d{3,5})$/', $codigo, $m)) {
                $anio = $m[1];
                $n = (int) $m[2];
                if (! isset($e['contador'][$anio]) || $e['contador'][$anio] < $n) {
                    $e['contador'][$anio] = $n;
                }
            }
        }

        return $e;
    }

    private function cargarEstado(): array
    {
        $d = $this->leerEstadoArchivo($this->raiz . '/estado.json');
        if ($d !== null) {
            return $this->normalizarEstado($d);
        }
        $b = $this->leerEstadoArchivo($this->raiz . '/estado.json.bak');
        if ($b !== null) {
            return $this->normalizarEstado($b);
        }

        return $this->reconstruirEstado();
    }

    private function guardarEstado(array $estado): void
    {
        $estado = $this->normalizarEstado($estado);
        $datos = $estado;
        foreach (['contador', 'claves'] as $k) {
            if ($datos[$k] === []) {
                $datos[$k] = new \stdClass();
            }
        }
        $json = $this->json($datos);
        $this->escribirAtomico($this->raiz . '/estado.json', $json);
        $this->escribirAtomico($this->raiz . '/estado.json.bak', $json);
    }

    private function maxConocido(int $anio, array $estado): int
    {
        $max = (int) ($estado['contador'][$anio] ?? 0);
        foreach ($this->archivos() as $codigo => $ruta) {
            if (preg_match('/^INC-(\d{4})-(\d{3,5})$/', $codigo, $m) && (int) $m[1] === $anio) {
                $max = max($max, (int) $m[2]);
            }
        }
        foreach ($estado['borrados'] as $b) {
            if (is_string($b) && preg_match('/^INC-(\d{4})-(\d{3,5})$/', $b, $m) && (int) $m[1] === $anio) {
                $max = max($max, (int) $m[2]);
            }
        }

        return $max;
    }
}
