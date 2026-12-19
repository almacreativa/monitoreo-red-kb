<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

namespace App\Plugins\Bitacora\Support;

use App\Models\Device;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\Severity;

/**
 * Fachada de la Bitácora para los hooks, la ruta y las vistas de LibreNMS.
 */
class Incidents
{
    public const TYPE = Modelo::TYPE;
    public const ACTIONS = Modelo::ACCIONES;
    public const CAUSES = Modelo::CAUSAS;
    public const CODE_RE = Modelo::CODE_RE;
    public const ALERTAS_A_LA_VISTA = 10;     // las últimas; las anteriores van plegadas en la ficha
    public const MAX_ALERTAS_VISTA = 2000;    // tope de lo que se muestra: se guardan todas

    public static function almacen(): Almacen
    {
        return new Almacen(getenv('BITACORA_DIR') ?: '/data/bitacora');
    }

    public static function lista(string $estado, int $pagina, int $porPagina = 20): array
    {
        $almacen = self::almacen();
        $indice = $almacen->indice();

        $counts = ['abierto' => 0, 'cerrado' => 0, 'todos' => count($indice)];
        foreach ($indice as $item) {
            $e = (string) ($item['estado'] ?? '');
            if ($e === 'abierto' || $e === 'cerrado') {
                $counts[$e]++;
            }
        }

        $filtrados = [];
        foreach ($indice as $clave => $item) {
            $item['codigo'] = (string) ($item['codigo'] ?? $clave);
            if ($estado === 'todos' || (string) ($item['estado'] ?? '') === $estado) {
                $filtrados[] = $item;
            }
        }

        $total = count($filtrados);
        $porPagina = max(1, $porPagina);
        $paginas = max(1, (int) ceil($total / $porPagina));
        $pagina = min(max(1, $pagina), $paginas);
        $paginaItems = array_slice($filtrados, ($pagina - 1) * $porPagina, $porPagina);

        $idsEquipos = [];
        foreach ($paginaItems as $item) {
            foreach (self::equiposDerivados($item['equipos'] ?? []) as $eq) {
                $idsEquipos[] = (int) $eq['id'];
            }
        }
        $existentes = self::equiposExistentes($idsEquipos);

        $incidentes = [];
        foreach ($paginaItems as $item) {
            $incidente = $almacen->leer((string) $item['codigo']);
            if ($incidente === null) {
                continue;
            }
            $incidentes[] = self::formatear($incidente, $existentes, false);
        }

        return [
            'incidentes' => $incidentes,
            'total' => $total,
            'pagina' => $pagina,
            'paginas' => $paginas,
            'porPagina' => $porPagina,
            'counts' => $counts,
        ];
    }

    public static function ver(string $codigo): ?array
    {
        $codigo = strtoupper(trim($codigo));
        if (! preg_match(Modelo::CODE_RE, $codigo)) {
            return null;
        }
        $almacen = self::almacen();
        $incidente = $almacen->leer($codigo);
        if ($incidente === null) {
            return null;
        }
        $ids = array_map(
            fn ($eq) => (int) $eq['id'],
            self::equiposDerivados(Modelo::derivar($incidente)['equipos'] ?? []),
        );
        return self::formatear($incidente, self::equiposExistentes($ids), true);
    }

    public static function deEquipo(int $id, int $max = 5): array
    {
        $abiertos = [];
        $cerrados = [];
        foreach (self::almacen()->indice() as $clave => $item) {
            $item['codigo'] = (string) ($item['codigo'] ?? $clave);
            $tiene = false;
            foreach (self::equiposDerivados($item['equipos'] ?? []) as $eq) {
                if ((int) $eq['id'] === $id) {
                    $tiene = true;
                    break;
                }
            }
            if (! $tiene) {
                continue;
            }
            $vista = self::formatearDesdeIndice($item);
            if ($vista['status'] === 'abierto') {
                $abiertos[] = $vista;
            } else {
                $cerrados[] = $vista;
            }
        }

        return array_slice(array_merge($abiertos, $cerrados), 0, max(0, $max));
    }

    public static function abiertos(): int
    {
        try {
            return (int) (self::almacen()->resumen()['abiertos'] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    public static function sincronizar(bool $esperar): array
    {
        $almacen = self::almacen();
        $resultado = $almacen->conBloqueo(function () use ($almacen): array {
            $estado = $almacen->estado();
            $cursor = (int) ($estado['cursor'] ?? 0);
            $maxId = (int) DB::table('eventlog')->max('event_id');
            if ($maxId < $cursor) {
                $cursor = 0;
            }
            $ultimo = max(0, $cursor - 200);
            $ingesta = new Ingesta($almacen);
            $nuevas = 0;
            $unidas = 0;
            $rechazadas = [];   // solo las nuevas: la ventana de ingesta vuelve a ver las anteriores
            $yaRechazadas = array_column($estado['rechazados'], 'event_id');
            $asignaciones = [];
            $codigos = [];
            $nombres = [];
            $autorizados = [];

            $nombreEquipo = function (int $id) use (&$nombres): string {
                return $nombres[$id] ?? "#{$id}";
            };
            $autorizado = function (?string $usuario) use (&$autorizados): bool {
                $k = (string) $usuario;
                if (! array_key_exists($k, $autorizados)) {
                    $autorizados[$k] = self::autorizado($usuario);
                }
                return $autorizados[$k];
            };

            while ($maxId > 0) {
                $filas = DB::table('eventlog')
                    ->where('type', self::TYPE)
                    ->where('event_id', '>', $ultimo)
                    ->where('event_id', '<=', $maxId)
                    ->orderBy('event_id')
                    ->limit(500)
                    ->get(['event_id', 'device_id', 'datetime', 'message', 'reference', 'username'])
                    ->map(fn ($fila) => (array) $fila)
                    ->all();
                if ($filas === []) {
                    break;
                }
                self::precargarNombres($filas, $nombres);
                $r = $ingesta->procesar($filas, $nombreEquipo, $autorizado, 'api', false);
                $nuevas += (int) ($r['nuevas'] ?? 0);
                $unidas += (int) ($r['unidas'] ?? 0);
                foreach (($r['rechazadas'] ?? []) as $rechazo) {
                    if (! in_array($rechazo['event_id'], $yaRechazadas)) {
                        $rechazadas[] = $rechazo;
                    }
                }
                foreach (($r['asignaciones'] ?? []) as $eventId => $codigo) {
                    $asignaciones[$eventId] = $codigo;
                }
                foreach (($r['codigos'] ?? []) as $codigo) {
                    $codigos[(string) $codigo] = true;
                }
                self::escribirReferencias($r['asignaciones'] ?? []);
                $ultimo = (int) end($filas)['event_id'];
                if (count($filas) < 500) {
                    break;
                }
            }

            try {
                foreach (self::asociarPorCodigo($almacen, max(0, $cursor - 200), $maxId) as $rechazo) {
                    if (! in_array($rechazo['event_id'], $yaRechazadas)) {
                        $rechazadas[] = $rechazo;
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Bitácora: no se asociaron alertas por código: ' . $e->getMessage());
            }

            if ($rechazadas !== []) {
                $almacen->anotarRechazos($rechazadas);
            }
            $almacen->guardarCursor($maxId);
            $congeladas = self::congelarAlertas($almacen);
            try {
                self::reponerAbiertos($almacen);
            } catch (\Throwable $e) {
                Log::warning('Bitácora: no se pudieron reponer aperturas en el eventlog: ' . $e->getMessage());
            }

            return [
                'nuevas' => $nuevas,
                'unidas' => $unidas,
                'rechazadas' => $rechazadas,
                'asignaciones' => $asignaciones,
                'codigos' => array_keys($codigos),
                'congeladas' => $congeladas,
                'cursor' => $maxId,
            ];
        }, $esperar);

        return $resultado ?? [
            'nuevas' => 0,
            'unidas' => 0,
            'rechazadas' => [],
            'asignaciones' => [],
            'codigos' => [],
            'congeladas' => 0,
            'cursor' => null,
            'ocupado' => true,
        ];
    }

    public static function alertas(array $incidente): array
    {
        $guardadas = $incidente['alertas']['lista'] ?? [];
        if ($incidente['alertas']['vigente'] ?? false) {
            return $guardadas;
        }
        $todas = array_column($guardadas, null, 'id') + array_column(self::alertasEnVivo($incidente), null, 'id');

        return collect($todas)->sortBy([['time', 'asc'], ['id', 'asc']])->values()->all();
    }

    /**
     * Alertas cuyo Ack nombra un incidente (INC-…). Se buscan en la nota vigente de cada alerta (Ack por web o API)
     * y en el eventlog, que guarda los Ack por web aunque la nota ya se haya reiniciado.
     *
     * @return list<array> Ack con un código que no existe
     */
    private static function asociarPorCodigo(Almacen $almacen, int $desde, int $hasta): array
    {
        $menciones = [];   // [codigo, device_id, rule_id, hasta]
        $rechazos = [];
        foreach (DB::table('alerts')->where('note', 'like', '%INC-%')->get(['device_id', 'rule_id', 'note']) as $a) {
            foreach (Modelo::codigosDeNotas((string) $a->note) as $codigo) {
                $menciones[] = [$codigo, (int) $a->device_id, (int) $a->rule_id, null];
            }
        }
        $borrados = $almacen->estado()['borrados'];
        $filas = DB::table('eventlog')->where('type', 'alert')->where('event_id', '>', $desde)->where('event_id', '<=', $hasta)
            ->where('message', 'like', '% acknowledged alert % note: %INC-%')->orderBy('event_id')->get(['event_id', 'datetime', 'message', 'reference', 'username']);
        foreach ($filas as $f) {
            $nota = substr((string) $f->message, strrpos((string) $f->message, ' note: '));
            $alerta = DB::table('alerts')->where('id', (int) $f->reference)->first(['device_id', 'rule_id']);
            foreach (Modelo::codigosEnTexto($nota) as $codigo) {
                if (! in_array($codigo, $borrados, true) && $almacen->leer($codigo) === null) {
                    $rechazos[] = ['event_id' => (int) $f->event_id, 'motivo' => 'ack_codigo', 'fecha' => (string) $f->datetime,
                        'mensaje' => (string) $f->message, 'usuario' => (string) $f->username];
                } elseif ($alerta) {
                    $menciones[] = [$codigo, (int) $alerta->device_id, (int) $alerta->rule_id, (string) $f->datetime];
                }
            }
        }
        foreach ($menciones as [$codigo, $equipo, $regla, $momento]) {
            if ($almacen->leer($codigo) === null) {
                continue;
            }
            $base = fn () => DB::table('alert_log')->where('alert_log.device_id', $equipo)->where('alert_log.rule_id', $regla);
            $disparo = $base()->where('state', 1)->when($momento, fn ($q) => $q->where('time_logged', '<=', $momento))->max('id');
            if ($disparo === null) {
                continue;
            }
            self::asociarFilas($almacen, $codigo, [$disparo, self::recuperacion($equipo, $regla, (int) $disparo)]);
        }
        // al recuperarse, LibreNMS vacía la nota: la recuperación se busca por la alerta ya asociada
        foreach ($almacen->indice() as $codigo => $item) {
            foreach (empty($item['alertas_sin_recuperar']) ? [] : Modelo::sinRecuperar($almacen->leer((string) $codigo) ?? []) as $id) {
                $a = DB::table('alert_log')->where('id', $id)->first(['device_id', 'rule_id']);
                $recupero = $a ? self::recuperacion((int) $a->device_id, (int) $a->rule_id, $id) : null;
                if ($recupero !== null) {
                    self::asociarFilas($almacen, (string) $codigo, [$recupero]);
                }
            }
        }

        return $rechazos;
    }

    private static function recuperacion(int $equipo, int $regla, int $disparo): ?int
    {
        $id = DB::table('alert_log')->where('device_id', $equipo)->where('rule_id', $regla)->where('state', 0)->where('id', '>', $disparo)->min('id');

        return $id === null ? null : (int) $id;
    }

    private static function asociarFilas(Almacen $almacen, string $codigo, array $ids): void
    {
        $lista = self::filasDeAlertas(DB::table('alert_log')->whereIn('alert_log.id', array_filter($ids)));
        $almacen->asociarAlertas($codigo, array_map(fn ($a) => $a + ['por_codigo' => true], $lista));
    }

    public static function congelarAlertas(Almacen $almacen, ?array $codigos = null, bool $esperarDiezMinutos = true): int
    {
        return (int) $almacen->conBloqueo(function () use ($almacen, $codigos, $esperarDiezMinutos): int {
            // el índice ya dice cuáles están cerrados y sin congelar: no se releen todos los archivos
            $listaCodigos = $codigos ?? array_keys(array_filter($almacen->indice(),
                fn ($i) => $i['estado'] === 'cerrado' && empty($i['alertas_congeladas'])));
            $limite = Carbon::now()->subMinutes(10);
            $total = 0;
            foreach ($listaCodigos as $codigo) {
                $codigo = (string) $codigo;
                try {
                    $incidente = $almacen->leer($codigo);
                } catch (\Throwable) {
                    continue;
                }
                if (! is_array($incidente) || ($incidente['alertas']['vigente'] ?? false)) {
                    continue;
                }
                $d = Modelo::derivar($incidente);
                if (($d['estado'] ?? null) !== 'cerrado' || empty($d['cerrado'])) {
                    continue;
                }
                if ($esperarDiezMinutos && Carbon::parse($d['cerrado'])->gt($limite)) {
                    continue;
                }
                try {
                    $almacen->congelarAlertas($codigo, self::alertasEnVivo($incidente, $d));
                    $total++;
                } catch (\Throwable $e) {
                    Log::warning("Bitácora: no se congelaron las alertas de {$codigo}: " . $e->getMessage());
                }
            }

            return $total;
        });
    }

    public static function autorizado(?string $usuario): bool
    {
        $usuario = trim((string) $usuario);
        if ($usuario === '') {
            return true;
        }
        $user = User::where('username', $usuario)->first();
        if (! $user) {
            return true;
        }

        return Permisos::registrar($user);
    }

    private static function formatear(array $incidente, array $existentes, bool $completo): array
    {
        $d = Modelo::derivar($incidente);
        $equipos = [];
        foreach (self::equiposDerivados($d['equipos'] ?? []) as $eq) {
            $id = (int) $eq['id'];
            $equipos[] = [
                'id' => $id,
                'name' => (string) ($eq['nombre'] !== '' ? $eq['nombre'] : "#{$id}"),
                'exists' => isset($existentes[$id]),
            ];
        }
        $item = [
            'code' => (string) ($d['codigo'] ?? ''),
            'title' => (string) ($d['titulo'] ?? ''),
            'status' => (string) ($d['estado'] ?? 'abierto'),
            'opened' => (string) ($d['abierto'] ?? ''),
            'closed' => $d['cerrado'] ?? null,
            'duration' => self::duracion($d),
            'devices' => $equipos,
            'timeline' => [],
        ];
        $timeline = [];
        foreach (($d['entradas'] ?? []) as $entrada) {
            $accion = (string) ($entrada['accion'] ?? 'nota');
            $tag = self::ACTIONS[$accion] ?? strtoupper($accion);
            if ($accion === 'cierre') {
                $tag .= ' · causa: ' . (($entrada['causa'] ?? '') ?: 'Sin clasificar');
            }
            $timeline[] = [
                'datetime' => (string) ($entrada['fecha'] ?? ''),
                'message' => "[{$tag}] " . (string) ($entrada['texto'] ?? ''),
                'username' => (string) ($entrada['usuario'] ?? ''),
                'devices' => array_map(
                    fn ($eq) => (string) ($eq['nombre'] !== '' ? $eq['nombre'] : '#' . $eq['id']),
                    self::equiposDerivados($entrada['equipos'] ?? []),
                ),
            ];
        }
        $item['timeline'] = $timeline;
        $alertas = self::alertas($incidente);
        $item += self::repartirAlertas($alertas, $completo);

        return $item;
    }

    private static function formatearDesdeIndice(array $d): array
    {
        $equipos = [];
        foreach (self::equiposDerivados($d['equipos'] ?? []) as $eq) {
            $equipos[] = [
                'id' => (int) $eq['id'],
                'name' => (string) $eq['nombre'],
            ];
        }

        return [
            'code' => (string) ($d['codigo'] ?? ''),
            'title' => (string) ($d['titulo'] ?? ''),
            'status' => (string) ($d['estado'] ?? 'abierto'),
            'opened' => (string) ($d['abierto'] ?? ''),
            'closed' => $d['cerrado'] ?? null,
            'duration' => self::duracion($d),
            'devices' => $equipos,
            'timeline' => [],
            'alerts' => [],
        ];
    }

    /**
     * Acepta equipos derivados como lista de {id,nombre} o como mapa id => nombre.
     */
    public static function equiposDerivados($equipos): array
    {
        if (! is_array($equipos)) {
            return [];
        }
        $lista = [];
        foreach ($equipos as $clave => $eq) {
            if (is_array($eq)) {
                $id = (int) ($eq['id'] ?? $eq['device_id'] ?? 0);
                $nombre = $eq['nombre'] ?? $eq['name'] ?? '';
                if ($id > 0) {
                    $lista[] = ['id' => $id, 'nombre' => (string) $nombre];
                }
            } elseif (is_numeric($clave) && is_scalar($eq)) {
                $id = (int) $clave;
                if ($id > 0) {
                    $lista[] = ['id' => $id, 'nombre' => (string) $eq];
                }
            }
        }

        return $lista;
    }

    /** Totales por regla y equipo, las últimas a la vista y, en la ficha, las anteriores para el plegable. */
    public static function repartirAlertas(array $alertas, bool $completo): array
    {
        $total = count($alertas);
        $grupos = [];
        foreach ($total > self::ALERTAS_A_LA_VISTA ? $alertas : [] as $a) {
            if ($a['state'] === 'disparada') {
                $k = $a['rule'] . "\0" . $a['device'];
                $grupos[$k] ??= ['rule' => $a['rule'], 'device' => $a['device'], 'n' => 0];
                $grupos[$k]['n']++;
            }
        }
        usort($grupos, fn ($x, $y) => [$y['n'], $x['rule'], $x['device']] <=> [$x['n'], $y['rule'], $y['device']]);
        $muestra = array_slice($alertas, -self::MAX_ALERTAS_VISTA);

        return [
            'alerts' => array_slice($alertas, -self::ALERTAS_A_LA_VISTA),
            'alertsMore' => $completo ? array_slice($muestra, 0, max(0, count($muestra) - self::ALERTAS_A_LA_VISTA)) : [],
            'alertsTotal' => $total,
            'alertsSummary' => $grupos,
        ];
    }

    private static function duracion(array $d): string
    {
        if (($d['estado'] ?? '') === 'cerrado' && ($d['segundos'] ?? null) !== null) {
            return Reportes::humano((int) $d['segundos']);
        }
        $abierto = $d['abierto'] ?? null;
        if (! $abierto) {
            return '';
        }

        return Reportes::humano(max(0, time() - Carbon::parse($abierto)->getTimestamp()));
    }

    private static function alertasEnVivo(array $incidente, ?array $d = null): array
    {
        $d ??= Modelo::derivar($incidente);
        $ids = array_map(fn ($eq) => (int) $eq['id'], self::equiposDerivados($d['equipos'] ?? []));
        $ids = array_values(array_filter(array_unique($ids), fn ($id) => $id > 0));
        if ($ids === [] || empty($d['abierto'])) {
            return [];
        }
        $desde = Carbon::parse($d['abierto'])->subMinutes(30);
        $cierre = empty($d['cerrado']) ? Carbon::now() : Carbon::parse($d['cerrado']);
        $hasta = $cierre->copy()->addMinutes(10);

        return self::filasDeAlertas(DB::table('alert_log')
            ->whereIn('alert_log.device_id', $ids)
            ->whereBetween('alert_log.time_logged', [$desde, $hasta]));
    }

    private static function filasDeAlertas(\Illuminate\Database\Query\Builder $consulta): array
    {
        $filas = $consulta
            ->join('alert_rules', 'alert_rules.id', '=', 'alert_log.rule_id')
            ->orderBy('alert_log.time_logged')
            ->orderBy('alert_log.id')
            ->get(['alert_log.id', 'alert_log.time_logged', 'alert_log.device_id', 'alert_log.state', 'alert_rules.name']);
        $nombres = self::nombresEquipos($filas->pluck('device_id')->all());
        $lista = [];
        foreach ($filas as $fila) {
            $idEquipo = (int) $fila->device_id;
            $lista[] = [
                'id' => (int) $fila->id,
                'time' => (string) $fila->time_logged,
                'device_id' => $idEquipo,
                'device' => $nombres[$idEquipo] ?? "#{$idEquipo}",
                'rule' => (string) $fila->name,
                'state' => $fila->state == 0 ? 'recuperada' : 'disparada',
            ];
        }

        return $lista;
    }

    private static function nombresEquipos(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $nombres = [];
        foreach (Device::whereIn('device_id', $ids)->get(['device_id', 'display', 'hostname']) as $device) {
            $nombre = $device->displayName();
            $nombres[(int) $device->device_id] = $nombre !== '' ? $nombre : '#' . $device->device_id;
        }

        return $nombres;
    }

    private static function equiposExistentes(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $existentes = [];
        foreach (Device::whereIn('device_id', $ids)->pluck('device_id') as $id) {
            $existentes[(int) $id] = true;
        }

        return $existentes;
    }

    private static function precargarNombres(array $filas, array &$cache): void
    {
        $ids = [];
        foreach ($filas as $fila) {
            $id = (int) ($fila['device_id'] ?? 0);
            if ($id > 0 && ! isset($cache[$id])) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return;
        }
        $nombres = self::nombresEquipos(array_values($ids));
        foreach ($ids as $id) {
            $cache[$id] = $nombres[$id] ?? "#{$id}";
        }
    }

    /**
     * Un incidente abierto sigue visible por la API aunque el eventlog haya purgado su apertura:
     * se vuelve a escribir la misma fila, con su fecha y su usuario originales.
     */
    private static function reponerAbiertos(Almacen $almacen): void
    {
        foreach ($almacen->indice() as $codigo => $item) {
            if (($item['estado'] ?? '') !== 'abierto') {
                continue;
            }
            $apertura = Modelo::ultimaApertura($almacen->leer((string) $codigo) ?? []);
            if ($apertura === null) {
                continue;
            }
            $eventos = array_slice($apertura['eventos'], -50);
            if ($eventos !== [] && DB::table('eventlog')->whereIn('event_id', $eventos)->where('reference', $codigo)->exists()) {
                continue;
            }
            $equipos = array_keys(self::equiposExistentes(array_column($apertura['equipos'], 'id')));
            $ids = DB::transaction(fn (): array => array_map(fn (int $id): int => (int) DB::table('eventlog')->insertGetId([
                'device_id' => $id,
                'datetime' => $apertura['fecha'],
                'message' => Modelo::mensaje('apertura', null, $apertura['texto']),
                'type' => self::TYPE,
                'reference' => $codigo,
                'severity' => Severity::Warning->value,
                'username' => (string) $apertura['usuario'],
            ], 'event_id'), $equipos));
            if ($ids !== []) {
                $almacen->adjuntarEventos((string) $codigo, $apertura['id'], $ids);
            }
        }
    }

    private static function escribirReferencias(array $asignaciones): void
    {
        $porCodigo = [];
        foreach ($asignaciones as $eventId => $codigo) {
            $porCodigo[(string) $codigo][] = (int) $eventId;
        }
        foreach ($porCodigo as $codigo => $ids) {
            foreach (array_chunk($ids, 500) as $lote) {
                DB::table('eventlog')
                    ->whereIn('event_id', $lote)
                    ->where(function ($q) use ($codigo): void {
                        $q->whereNull('reference')->orWhere('reference', '<>', $codigo);
                    })
                    ->update(['reference' => $codigo]);
            }
        }
    }
}
