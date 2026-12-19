{{-- SPDX-License-Identifier: GPL-3.0-or-later · Copyright (c) 2026 Alma Creativa --}}
<div class="container-fluid">
    @if($ok)
        <div class="alert alert-success" id="bit-ok">{{ $ok }}</div>
    @endif
    @if(count($messages))
        <div class="alert alert-danger" id="bit-error">
            <strong>No se registró.</strong>
            @foreach($messages as $m)<div>{{ $m }}</div>@endforeach
            <small>Lo que escribiste sigue en el formulario: corregilo y volvé a enviar.</small>
        </div>
    @endif
    @if($avisoRegistro)
        <div class="alert alert-warning" id="bit-aviso-registro">
            <i class="fa fa-exclamation-triangle"></i> {{ $avisoRegistro }}
        </div>
    @endif
    @if($aviso)
        <div class="alert alert-warning" id="bit-aviso">
            <i class="fa fa-exclamation-triangle"></i> {{ $aviso }}
            @if(count($rechazos))
                <details style="margin-top:6px"><summary style="cursor:pointer">Ver detalle</summary>
                    <table class="table table-condensed small" style="margin:6px 0 0">
                        @foreach($rechazos as $r)
                            <tr><td style="white-space:nowrap">{{ $r['fecha'] }}</td><td>{{ $r['usuario'] }}</td>
                                <td>{{ \App\Plugins\Bitacora\Support\Ingesta::MOTIVOS[$r['motivo']] ?? $r['motivo'] }}</td>
                                <td>{{ \Illuminate\Support\Str::limit((string) $r['mensaje'], 120) }}</td></tr>
                        @endforeach
                    </table>
                </details>
            @endif
        </div>
    @endif

    <div class="row">
        <div class="col-md-8">
            @if($ver)
                <p><a href="{{ url('plugin/Bitacora') }}?estado={{ urlencode($filter) }}">&larr; Volver a la lista</a></p>
                @if($unico === null)
                    <div class="alert alert-warning">No se encontró el incidente {{ $ver }}.</div>
                @endif
            @else
                <div class="btn-group" role="group" style="margin-bottom:12px">
                    @foreach(['abierto' => 'Abiertos', 'cerrado' => 'Cerrados', 'todos' => 'Todos'] as $k => $label)
                        <a class="btn btn-default {{ $filter === $k ? 'active' : '' }}" href="{{ url('plugin/Bitacora') }}?estado={{ $k }}">
                            {{ $label }} @if($k !== 'todos')<span class="badge">{{ $counts[$k] ?? 0 }}</span>@endif
                        </a>
                    @endforeach
                </div>
                <a class="btn btn-default" style="margin:0 0 12px 8px" href="{{ url('plugin/Bitacora') }}?vista=reportes"><i class="fa fa-bar-chart"></i> Reportes</a>
                <p class="text-muted small">Página {{ $pagina }} de {{ $paginas }} · {{ $total }} incidente(s)</p>
            @endif

            @forelse($incidents as $i)
                <div class="panel panel-{{ $i['status'] === 'abierto' ? 'danger' : 'success' }}" id="{{ $i['code'] }}"
                     style="scroll-margin-top:70px;@if($preset === $i['code']) box-shadow:0 0 0 3px #337ab7 @endif">
                    <div class="panel-heading">
                        <strong>{{ $i['code'] }}</strong> · {{ $i['title'] }}
                        <span class="pull-right">
                            <span class="label label-{{ $i['status'] === 'abierto' ? 'danger' : 'success' }}">{{ $i['status'] }}</span>
                            {{ $i['duration'] }}
                        </span>
                    </div>
                    <div class="panel-body">
                        <p><strong>Equipos ({{ count($i['devices']) }}):</strong>
                            @foreach($i['devices'] as $d)
                                @if(! empty($d['exists']))
                                    <a href="{{ url('device/' . $d['id']) }}" class="label label-default" style="display:inline-block;margin:2px">{{ $d['name'] }}</a>
                                @else
                                    <span class="label label-default" style="display:inline-block;margin:2px" title="Equipo dado de baja">{{ $d['name'] }}</span>
                                @endif
                            @endforeach
                        </p>
                        <p class="text-muted">Abierto: {{ $i['opened'] }} @if($i['closed']) · Cerrado: {{ $i['closed'] }} @endif</p>

                        <strong>Línea de tiempo</strong>
                        <table class="table table-condensed">
                            @forelse($i['timeline'] as $t)
                                <tr>
                                    <td style="white-space:nowrap">{{ $t['datetime'] }}</td>
                                    <td style="white-space:pre-line">{{ $t['message'] }}</td>
                                    <td class="text-muted">{{ $t['username'] }}</td>
                                    <td class="text-muted">{{ count($t['devices']) }} equipo(s)</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-muted">Sin entradas.</td></tr>
                            @endforelse
                        </table>

                        <strong>Alertas de esos equipos durante el incidente ({{ $i['alertsTotal'] }})</strong>
                        <div class="text-muted small" style="margin-bottom:4px">
                            Asociadas automáticamente: alertas de los equipos del incidente desde 30 min antes de la apertura
                            hasta 10 min después del cierre. Para sumar otra, escribí
                            {{ $i['code'] }} en la nota de su Ack.
                        </div>
                        @if(count($i['alertsSummary']))
                            <table class="table table-condensed" style="width:auto;margin-bottom:8px">
                                <tr class="text-muted"><td>Disparadas</td><td>Regla</td><td>Equipo</td></tr>
                                @foreach(array_slice($i['alertsSummary'], 0, 8) as $r)
                                    <tr><td class="text-right"><strong>{{ $r['n'] }}</strong></td><td>{{ $r['rule'] }}</td><td>{{ $r['device'] }}</td></tr>
                                @endforeach
                                @if(count($i['alertsSummary']) > 8)
                                    <tr><td class="text-right">{{ array_sum(array_column(array_slice($i['alertsSummary'], 8), 'n')) }}</td><td colspan="2">en otras {{ count($i['alertsSummary']) - 8 }} combinaciones de regla y equipo</td></tr>
                                @endif
                            </table>
                        @endif
                        @if(count($i['alertsMore']))
                            <details style="margin-bottom:8px"><summary style="cursor:pointer">Ver las {{ count($i['alertsMore']) }} alertas anteriores</summary>
                                @if($i['alertsTotal'] > count($i['alertsMore']) + count($i['alerts']))
                                    <div class="text-muted small">Hay {{ $i['alertsTotal'] }} en total: se muestran las más recientes y se conservan todas.</div>
                                @endif
                                <table class="table table-condensed table-striped">
                                @foreach($i['alertsMore'] as $a)
                                    <tr>
                                        <td style="white-space:nowrap">{{ $a['time'] }}</td>
                                        <td>{{ $a['device'] }}</td>
                                        <td>{{ $a['rule'] }}</td>
                                        <td><span class="label label-{{ $a['state'] === 'recuperada' ? 'success' : 'warning' }}">{{ $a['state'] }}</span>@if(! empty($a['por_codigo'])) <span class="label label-info" title="La nota de su Ack nombra este incidente">por código</span>@endif</td>
                                    </tr>
                                @endforeach
                                </table>
                            </details>
                        @endif
                        @if($i['alertsTotal'] > count($i['alerts']))
                            <div class="text-muted small">
                                Las últimas {{ count($i['alerts']) }} de {{ $i['alertsTotal'] }}:
                                @if(! $ver)
                                    <a href="{{ url('plugin/Bitacora') }}?ver={{ urlencode($i['code']) }}">ver todas en la ficha</a>
                                @endif
                            </div>
                        @endif
                        @if(count($i['alerts']))
                            <table class="table table-condensed table-striped">
                                @foreach($i['alerts'] as $a)
                                    <tr>
                                        <td style="white-space:nowrap">{{ $a['time'] }}</td>
                                        <td>{{ $a['device'] }}</td>
                                        <td>{{ $a['rule'] }}</td>
                                        <td><span class="label label-{{ $a['state'] === 'recuperada' ? 'success' : 'warning' }}">{{ $a['state'] }}</span>@if(! empty($a['por_codigo'])) <span class="label label-info" title="La nota de su Ack nombra este incidente">por código</span>@endif</td>
                                    </tr>
                                @endforeach
                            </table>
                        @else
                            <p class="text-muted">Ninguna.</p>
                        @endif

                        @if($canWrite)
                            <a class="btn btn-primary" href="{{ url('plugin/Bitacora') }}?ver={{ urlencode($i['code']) }}">
                                <i class="fa fa-pencil fa-fw"></i> {{ $i['status'] === 'abierto' ? 'Agregar nota o cerrar' : 'Agregar nota o reabrir' }}
                            </a>
                        @endif
                    </div>
                </div>
            @empty
                <p class="text-muted">No hay incidentes en esta vista.</p>
            @endforelse

            @if(! $ver && $paginas > 1)
                <nav aria-label="Paginación de la Bitácora">
                    <ul class="pagination">
                        <li class="{{ $pagina <= 1 ? 'disabled' : '' }}">
                            <a href="{{ url('plugin/Bitacora') }}?estado={{ urlencode($filter) }}&pagina={{ max(1, $pagina - 1) }}">&laquo;</a>
                        </li>
                        <li class="active"><span>{{ $pagina }} / {{ $paginas }}</span></li>
                        <li class="{{ $pagina >= $paginas ? 'disabled' : '' }}">
                            <a href="{{ url('plugin/Bitacora') }}?estado={{ urlencode($filter) }}&pagina={{ min($paginas, $pagina + 1) }}">&raquo;</a>
                        </li>
                    </ul>
                </nav>
            @endif
        </div>

        <div class="col-md-4" id="bit-form" style="position:sticky;top:60px">
            @if($canWrite)
                @php
                    if (! $presetIncident) {
                        $opcionesAccion = array_map(fn ($v) => ucfirst(strtolower($v)), $actions);
                        $accionVieja = $old['accion'] ?? '';
                    } elseif ($presetIncident['status'] === 'cerrado') {
                        $opcionesAccion = ['nota' => 'Nota (post-mortem, no lo reabre)', 'apertura' => 'Reabrir el incidente'];
                        $accionVieja = $old['accion'] ?? 'nota';
                    } else {
                        $opcionesAccion = ['nota' => 'Nota', 'cierre' => 'Cerrar el incidente'];
                        $accionVieja = $old['accion'] ?? 'nota';
                    }
                    $equiposViejos = array_map('intval', (array) ($old['equipos'] ?? []));
                @endphp
                <div class="panel {{ $presetIncident ? 'panel-primary' : 'panel-default' }}">
                    <div class="panel-heading">
                        @if($presetIncident)
                            <strong>Agregar a {{ $presetIncident['code'] }}</strong> ({{ $presetIncident['status'] }})
                            <a href="{{ url('plugin/Bitacora') }}?estado={{ urlencode($filter) }}" class="pull-right" style="color:#fff">Cancelar ✕</a>
                            <div class="small" style="margin-top:4px">{{ \Illuminate\Support\Str::limit($presetIncident['title'], 110) }}</div>
                        @else
                            <strong>Registrar nuevo incidente o entrada</strong>
                        @endif
                    </div>
                    <div class="panel-body">
                        <form method="post" action="{{ url('plugin/v1/Bitacora') }}" id="bit-form-el" novalidate>
                            @csrf
                            <input type="hidden" name="clave" value="{{ $clave }}">
                            <div class="form-group">
                                <label>Acción</label>
                                <select name="accion" class="form-control" id="bit-action">
                                    @foreach($opcionesAccion as $k => $label)
                                        <option value="{{ $k }}" @selected($accionVieja === $k)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Código</label>
                                <input name="codigo" id="bit-code" class="form-control" list="bit-codes" autocomplete="off"
                                       value="{{ $old['codigo'] ?? $preset }}" placeholder="{{ $nextCode ?: 'nuevo' }} (vacío = nuevo)" @if($presetIncident) readonly @endif>
                                <datalist id="bit-codes">
                                    @foreach($incidentList as $c)
                                        <option value="{{ $c['code'] }}">{{ $c['status'] }} · {{ $c['title'] }}</option>
                                    @endforeach
                                </datalist>
                                <small class="text-muted" id="bit-code-help"></small>
                            </div>
                            <div class="form-group">
                                <label>Equipos</label>
                                <select name="equipos[]" id="bit-devices" class="form-control" multiple style="width:100%">
                                    @foreach(collect($deviceIndex)->whereIn('id', $equiposViejos) as $d)
                                        <option value="{{ $d['id'] }}" selected>{{ $d['text'] }}</option>
                                    @endforeach
                                </select>
                                <small class="text-muted">Escribí parte del nombre, código, IP o sitio; podés elegir varios.
                                    En notas y cierres, vacío = los del incidente.</small>
                            </div>
                            <div class="form-group">
                                <label>… o todo un grupo</label>
                                <select name="grupo" id="bit-group" class="form-control" style="width:100%">
                                    <option value="">—</option>
                                    @foreach($groups as $g)
                                        <option value="{{ $g->id }}" @selected((string) ($old['grupo'] ?? '') === (string) $g->id)>{{ $g->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Cuándo ocurrió (opcional)</label>
                                <input type="datetime-local" name="inicio" class="form-control" value="{{ $old['inicio'] ?? '' }}">
                                <small class="text-muted">Para registrar a posteriori. Vacío = ahora. No puede ser futura.</small>
                            </div>
                            <div class="form-group" id="bit-cause">
                                <label>Causa (al cerrar)</label>
                                <select name="causa" class="form-control">
                                    <option value="">—</option>
                                    @foreach($causes as $k => $label)
                                        <option value="{{ $k }}" @selected(($old['causa'] ?? '') === $k)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Descripción</label>
                                <textarea name="texto" class="form-control" rows="4" maxlength="500"
                                          placeholder="Qué pasó / qué se hizo / quién se encarga">{{ $old['texto'] ?? '' }}</textarea>
                                <small class="text-muted"><span id="bit-count">0</span>/500</small>
                            </div>
                            <button class="btn btn-primary" type="submit">Registrar</button>
                        </form>
                    </div>
                </div>
            @endif
            <div class="panel panel-default">
                <div class="panel-body text-muted small">
                    Los registros se guardan en el almacén propio de la Bitácora y se copian al <a href="{{ url('eventlog') }}">eventlog</a> de los equipos elegidos
                    (tipo <code>incidencia</code>, referencia = código). Un mismo código en varios equipos agrupa sus alertas
                    en un solo incidente; sus alertas se asocian solas por equipo y período. Bitácora 1.0.0.
                </div>
            </div>
        </div>
    </div>
</div>

@if($canWrite)
<script>
    $(function () {
        var equipos = @json($deviceIndex);
        var nextCodeHint = @json($nextCode ?: 'nuevo');
        $('#bit-devices').select2({
            theme: 'bootstrap', width: '100%', multiple: true, closeOnSelect: false,
            placeholder: 'Buscar equipos (' + equipos.length + ')…',
            ajax: {
                delay: 150,
                transport: function (params, success) {
                    var words = (params.data.term || '').toLowerCase().split(/\s+/).filter(Boolean);
                    var hits = equipos.filter(function (e) {
                        return words.every(function (w) { return e.s.indexOf(w) !== -1; });
                    });
                    var page = params.data.page || 1, per = 30;
                    success({results: hits.slice((page - 1) * per, page * per), pagination: {more: hits.length > page * per}});
                    return {abort: function () {}};
                }
            }
        });
        var refresh = function () {
            var a = $('#bit-action').val();
            $('#bit-cause').toggle(a === 'cierre');
            if (!$('#bit-code').prop('readonly')) {
                $('#bit-code-help').text(a === 'apertura'
                    ? 'Vacío = incidente nuevo (' + nextCodeHint + '). Con un código existente, lo reabre.'
                    : 'Elegí el incidente: escribí «INC» y aparecen los existentes.');
            }
        };
        $('#bit-action').on('change', refresh); refresh();
        var $txt = $('textarea[name="texto"]');
        var count = function () { $('#bit-count').text($txt.val().length); };
        $txt.on('input', count); count();

        var fieldError = function ($el, msg) {
            var $g = $el.closest('.form-group').addClass('has-error');
            $('<span class="help-block bit-err"></span>').text(msg).appendTo($g);
        };
        $('#bit-form-el').on('submit', function (e) {
            $('.bit-err').remove(); $('.has-error').removeClass('has-error');
            var a = $('#bit-action').val(), code = $.trim($('#bit-code').val()).toUpperCase(), ok = true;
            if (code && !/^INC-\d{4}-\d{3,5}$/.test(code)) { fieldError($('#bit-code'), 'Formato: INC-AAAA-NNN (por ejemplo ' + nextCodeHint + ').'); ok = false; }
            if (a !== 'apertura' && !code) { fieldError($('#bit-code'), 'Para una nota o un cierre elegí el incidente.'); ok = false; }
            if (a === 'apertura' && !($('#bit-devices').val() || []).length && !$('#bit-group').val()) {
                fieldError($('#bit-devices'), 'Elegí al menos un equipo o un grupo.'); ok = false;
            }
            if (a === 'cierre' && !$('select[name="causa"]').val()) {
                fieldError($('select[name="causa"]'), 'Elegí la causa del cierre.'); ok = false;
            }
            if (!$.trim($txt.val())) { fieldError($txt, 'Escribí qué pasó o qué se hizo.'); ok = false; }
            if (!ok) { e.preventDefault(); $('html,body').animate({scrollTop: $('.has-error').first().offset().top - 90}, 200); }
        });
        $('#bit-group').select2({theme: 'bootstrap', width: '100%', placeholder: '—', allowClear: true});
    });
</script>
@endif
