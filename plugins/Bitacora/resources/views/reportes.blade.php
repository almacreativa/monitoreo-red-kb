{{-- SPDX-License-Identifier: GPL-3.0-or-later · Copyright (c) 2026 Alma Creativa --}}
@php
    $base = url('plugin/Bitacora');
    $h = fn ($s) => \App\Plugins\Bitacora\Support\Reportes::humano($s);
    $rango = http_build_query(array_filter(['desde' => $desde, 'hasta' => $hasta]));
@endphp
<div class="container-fluid" id="bit-reportes">
    <p><a href="{{ $base }}">&larr; Volver a los incidentes</a></p>
    @if($error)<div class="alert alert-danger" id="bit-error">{{ $error }}</div>@endif
    @if($aviso)<div class="alert alert-warning" id="bit-aviso"><i class="fa fa-exclamation-triangle"></i> {{ $aviso }}</div>@endif

    <form method="get" action="{{ $base }}" class="form-inline" style="margin-bottom:8px">
        <input type="hidden" name="vista" value="reportes">
        <label for="bit-desde">Abiertos desde</label> <input type="date" class="form-control input-sm" id="bit-desde" name="desde" value="{{ $desde }}">
        <label for="bit-hasta">hasta</label> <input type="date" class="form-control input-sm" id="bit-hasta" name="hasta" value="{{ $hasta }}">
        <button class="btn btn-primary btn-sm" type="submit">Ver</button>
        @if($r)
            <a class="btn btn-default btn-sm" id="bit-csv" href="{{ url('plugin/v1/Bitacora') }}?csv=1{{ $rango !== '' ? '&' . $rango : '' }}"><i class="fa fa-download"></i> Descargar CSV</a>
        @endif
    </form>
    <p class="small">
        @foreach($atajos as $nombre => $a)
            <a href="{{ $base }}?{{ http_build_query(['vista' => 'reportes'] + $a) }}">{{ $nombre }}</a>@if(! $loop->last) · @endif
        @endforeach
    </p>

    @if($r)
        @if($r['total'] === 0)
            <p class="text-muted">No hay incidentes abiertos en ese período.</p>
        @else
            <table class="table table-condensed" id="bit-totales" style="width:auto">
                <tr><th>Incidentes</th><th>Cerrados</th><th>Abiertos</th><th>Duración media (MTTR)</th><th>Mediana</th><th>Máxima</th><th>Suma</th></tr>
                <tr style="font-size:18px">
                    <td>{{ $r['total'] }}</td><td>{{ $r['cerrados'] }}</td><td>{{ $r['abiertos'] }}</td><td>{{ $h($r['media']) }}</td><td>{{ $h($r['mediana']) }}</td>
                    <td>{{ $h($r['maximo']['segundos'] ?? null) }} @if($r['maximo'])<a class="small" href="{{ $base }}?ver={{ $r['maximo']['codigo'] }}">{{ $r['maximo']['codigo'] }}</a>@endif</td>
                    <td>{{ $r['maximo'] ? $h($r['suma']) : '—' }}</td>
                </tr>
            </table>
            @if(count($r['excluidos']))
                <div class="alert alert-warning">Fuera de las duraciones por tener fechas imposibles: {{ implode(', ', $r['excluidos']) }}.</div>
            @endif

            <div class="row">
                @foreach(['por_causa' => ['Por causa', 'nombre'], 'por_mes' => ['Por mes de apertura', 'mes'], 'por_equipo' => ['Por equipo', 'nombre']] as $k => [$titulo, $campo])
                    <div class="col-md-{{ $k === 'por_equipo' ? 12 : 6 }}">
                        <h4>{{ $titulo }}</h4>
                        <table class="table table-condensed table-striped" id="bit-{{ $k }}">
                            <tr><th>{{ $k === 'por_mes' ? 'Mes' : ($k === 'por_causa' ? 'Causa' : 'Equipo') }}</th><th class="text-right">Incidentes</th><th class="text-right">Cerrados</th>
                                <th class="text-right">Media</th><th class="text-right">Mediana</th><th class="text-right">Suma</th></tr>
                            @foreach($r[$k] as $f)
                                <tr><td>{{ $f[$campo] }}</td><td class="text-right">{{ $f['incidentes'] }}</td><td class="text-right">{{ $f['cerrados'] }}</td>
                                    <td class="text-right">{{ $h($f['media']) }}</td><td class="text-right">{{ $h($f['mediana']) }}</td><td class="text-right">{{ $f['cerrados'] ? $h($f['suma']) : '—' }}</td></tr>
                            @endforeach
                        </table>
                        @if($k === 'por_equipo')
                            <p class="text-muted small">Un incidente con varios equipos cuenta completo en cada uno: la suma por equipo puede superar el total.</p>
                        @endif
                    </div>
                @endforeach
            </div>

            @if(count($r['abiertos_lista']))
                <h4>Todavía abiertos</h4>
                <table class="table table-condensed table-striped" id="bit-abiertos">
                    @foreach($r['abiertos_lista'] as $i)
                        <tr><td style="white-space:nowrap"><a href="{{ $base }}?ver={{ $i['codigo'] }}">{{ $i['codigo'] }}</a></td><td>{{ $i['titulo'] }}</td>
                            <td style="white-space:nowrap">{{ $i['abierto'] }}</td><td class="text-right" style="white-space:nowrap">{{ $h($i['antiguedad']) }}</td></tr>
                    @endforeach
                </table>
            @endif
        @endif
        <p class="text-muted small">La duración va de la apertura al cierre y no cuenta el tiempo entre un cierre y una reapertura. Media, mediana, máxima y suma usan solo incidentes cerrados.
            El período se aplica a la fecha de apertura, con los dos días incluidos. Bitácora 0.4.0.</p>
    @endif
</div>
