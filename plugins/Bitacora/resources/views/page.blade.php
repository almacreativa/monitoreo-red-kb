{{-- SPDX-License-Identifier: GPL-3.0-or-later · Copyright (c) 2026 Alma Creativa --}}
<div class="container-fluid">
    @if(count($messages))
        <div class="alert alert-danger" id="bit-error">
            <strong>No se registró.</strong> @foreach($messages as $m) {{ $m }} @endforeach
            <br><small>Lo que escribiste sigue en el formulario: corregilo y volvé a enviar.</small>
        </div>
    @endif

    <div class="row">
        <div class="col-md-8">
            <div class="btn-group" role="group" style="margin-bottom:12px">
                @foreach(['abierto' => 'Abiertos', 'cerrado' => 'Cerrados', 'todos' => 'Todos'] as $k => $label)
                    <a class="btn btn-default {{ $filter === $k ? 'active' : '' }}" href="{{ url('plugin/Bitacora') }}?estado={{ $k }}">
                        {{ $label }} @if($k !== 'todos')<span class="badge">{{ $counts[$k] ?? 0 }}</span>@endif
                    </a>
                @endforeach
            </div>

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
                                <a href="{{ url('device/' . $d['id']) }}" class="label label-default" style="display:inline-block;margin:2px">{{ $d['name'] }}</a>
                            @endforeach
                        </p>
                        <p class="text-muted">Abierto: {{ $i['opened'] }} @if($i['closed']) · Cerrado: {{ $i['closed'] }} @endif</p>

                        <strong>Línea de tiempo</strong>
                        <table class="table table-condensed">
                            @foreach($i['timeline'] as $t)
                                <tr>
                                    <td style="white-space:nowrap">{{ $t['datetime'] }}</td>
                                    <td>{{ $t['message'] }}</td>
                                    <td class="text-muted">{{ $t['username'] }}</td>
                                    <td class="text-muted">{{ count($t['devices']) }} equipo(s)</td>
                                </tr>
                            @endforeach
                        </table>

                        <strong>Alertas de esos equipos durante el incidente ({{ count($i['alerts']) }})</strong>
                        <div class="text-muted small" style="margin-bottom:4px">
                            Asociadas automáticamente: alertas de los equipos del incidente desde 30 min antes de la apertura
                            hasta 10 min después del cierre. Para sumar las de otro equipo, agregalo con una nota.
                        </div>
                        @if(count($i['alerts']))
                            <table class="table table-condensed table-striped">
                                @foreach($i['alerts'] as $a)
                                    <tr>
                                        <td style="white-space:nowrap">{{ $a['time'] }}</td>
                                        <td>{{ $a['device'] }}</td>
                                        <td>{{ $a['rule'] }}</td>
                                        <td><span class="label label-{{ $a['state'] === 'recuperada' ? 'success' : 'warning' }}">{{ $a['state'] }}</span></td>
                                    </tr>
                                @endforeach
                            </table>
                        @else
                            <p class="text-muted">Ninguna.</p>
                        @endif

                        @if($canWrite)
                            <a class="btn btn-primary" href="{{ url('plugin/Bitacora') }}?estado={{ $filter }}&code={{ $i['code'] }}#{{ $i['code'] }}">
                                <i class="fa fa-pencil fa-fw"></i> {{ $i['status'] === 'abierto' ? 'Agregar nota o cerrar' : 'Agregar nota o reabrir' }}
                            </a>
                        @endif
                    </div>
                </div>
            @empty
                <p class="text-muted">No hay incidentes en esta vista.</p>
            @endforelse
        </div>

        <div class="col-md-4" id="bit-form" style="position:sticky;top:60px">
            @if($canWrite)
                <div class="panel {{ $presetIncident ? 'panel-primary' : 'panel-default' }}">
                    <div class="panel-heading">
                        @if($presetIncident)
                            <strong>Agregar a {{ $presetIncident['code'] }}</strong> ({{ $presetIncident['status'] }})
                            <a href="{{ url('plugin/Bitacora') }}?estado={{ $filter }}" class="pull-right" style="color:#fff">Cancelar ✕</a>
                            <div class="small" style="margin-top:4px">{{ \Illuminate\Support\Str::limit($presetIncident['title'], 110) }}</div>
                        @else
                            <strong>Registrar nuevo incidente o entrada</strong>
                        @endif
                    </div>
                    <div class="panel-body">
                        <form method="post" action="{{ route('plugin.update', 'Bitacora') }}" id="bit-form-el" novalidate>
                            @csrf
                            <div class="form-group">
                                <label>Acción</label>
                                <select name="settings[pending][0][action]" class="form-control" id="bit-action">
                                    @if(! $presetIncident)
                                        @foreach($actions as $k => $label)
                                            <option value="{{ $k }}" @selected(($old['action'] ?? '') === $k)>{{ ucfirst(strtolower($label)) }}</option>
                                        @endforeach
                                    @elseif($presetIncident['status'] === 'cerrado')
                                        <option value="nota" selected>Nota (post-mortem, no lo reabre)</option>
                                        <option value="apertura">Reabrir el incidente</option>
                                    @else
                                        <option value="nota" selected>Nota</option>
                                        <option value="cierre">Cerrar el incidente</option>
                                    @endif
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Código</label>
                                <input name="settings[pending][0][code]" id="bit-code" class="form-control" list="bit-codes" autocomplete="off"
                                       value="{{ $old['code'] ?? $preset }}" placeholder="{{ $nextCode }} (vacío = nuevo)" @if($presetIncident) readonly @endif>
                                <datalist id="bit-codes">
                                    @foreach($incidentList as $c)
                                        <option value="{{ $c['code'] }}">{{ $c['status'] }} · {{ $c['title'] }}</option>
                                    @endforeach
                                </datalist>
                                <small class="text-muted" id="bit-code-help"></small>
                            </div>
                            <div class="form-group">
                                <label>Equipos</label>
                                <select name="settings[pending][0][devices][]" id="bit-devices" class="form-control" multiple style="width:100%">
                                    @foreach(collect($deviceIndex)->whereIn('id', array_map('intval', (array) ($old['devices'] ?? []))) as $d)
                                        <option value="{{ $d['id'] }}" selected>{{ $d['text'] }}</option>
                                    @endforeach
                                </select>
                                <small class="text-muted">Escribí parte del nombre, código, IP o sitio; podés elegir varios.
                                    En notas y cierres, vacío = los del incidente.</small>
                            </div>
                            <div class="form-group">
                                <label>… o todo un grupo</label>
                                <select name="settings[pending][0][group]" id="bit-group" class="form-control" style="width:100%">
                                    <option value="">—</option>
                                    @foreach($groups as $g)
                                        <option value="{{ $g->id }}" @selected((string) ($old['group'] ?? '') === (string) $g->id)>{{ $g->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Cuándo ocurrió (opcional)</label>
                                <input type="datetime-local" name="settings[pending][0][start]" class="form-control" value="{{ $old['start'] ?? '' }}">
                                <small class="text-muted">Para registrar a posteriori. Vacío = ahora.</small>
                            </div>
                            <div class="form-group" id="bit-cause">
                                <label>Causa (al cerrar)</label>
                                <select name="settings[pending][0][cause]" class="form-control">
                                    <option value="">—</option>
                                    @foreach($causes as $k => $label)
                                        <option value="{{ $k }}" @selected(($old['cause'] ?? '') === $k)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Descripción</label>
                                <textarea name="settings[pending][0][text]" class="form-control" rows="4" maxlength="500"
                                          placeholder="Qué pasó / qué se hizo / quién se encarga">{{ $old['text'] ?? '' }}</textarea>
                                <small class="text-muted"><span id="bit-count">0</span>/500</small>
                            </div>
                            <button class="btn btn-primary" type="submit">Registrar</button>
                        </form>
                    </div>
                </div>
            @endif
            <div class="panel panel-default">
                <div class="panel-body text-muted small">
                    Cada registro se guarda en el <a href="{{ url('eventlog') }}">eventlog</a> de los equipos elegidos
                    (tipo <code>incidencia</code>, referencia = código). Un mismo código en varios equipos agrupa sus alertas
                    en un solo incidente; sus alertas se asocian solas por equipo y período. Bitácora 0.1.1 (beta) — repo KB, docs/10.
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    $(function () {
        // Equipos: índice local filtrado en el navegador (palabras en AND), paginado de a 30
        var equipos = @json($deviceIndex);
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
        // "Causa" solo al cerrar; ayuda del código según la acción
        var refresh = function () {
            var a = $('#bit-action').val();
            $('#bit-cause').toggle(a === 'cierre');
            if (!$('#bit-code').prop('readonly')) {
                $('#bit-code-help').text(a === 'apertura'
                    ? 'Vacío = incidente nuevo ({{ $nextCode }}). Con un código existente, lo reabre.'
                    : 'Elegí el incidente: escribí «INC» y aparecen los existentes.');
            }
        };
        $('#bit-action').on('change', refresh); refresh();
        var $txt = $('textarea[name="settings[pending][0][text]"]');
        var count = function () { $('#bit-count').text($txt.val().length); };
        $txt.on('input', count); count();

        // Validación antes de enviar: marca el campo y NO borra nada
        var fieldError = function ($el, msg) {
            var $g = $el.closest('.form-group').addClass('has-error');
            $('<span class="help-block bit-err"></span>').text(msg).appendTo($g);
        };
        $('#bit-form-el').on('submit', function (e) {
            $('.bit-err').remove(); $('.has-error').removeClass('has-error');
            var a = $('#bit-action').val(), code = $.trim($('#bit-code').val()).toUpperCase(), ok = true;
            if (code && !/^INC-\d{4}-\d{3,5}$/.test(code)) { fieldError($('#bit-code'), 'Formato: INC-AAAA-NNN (por ejemplo {{ $nextCode }}).'); ok = false; }
            if (a !== 'apertura' && !code) { fieldError($('#bit-code'), 'Para una nota o un cierre elegí el incidente.'); ok = false; }
            if (a === 'apertura' && !($('#bit-devices').val() || []).length && !$('#bit-group').val()) {
                fieldError($('#bit-devices'), 'Elegí al menos un equipo o un grupo.'); ok = false;
            }
            if (a === 'cierre' && !$('select[name="settings[pending][0][cause]"]').val()) {
                fieldError($('select[name="settings[pending][0][cause]"]'), 'Elegí la causa del cierre.'); ok = false;
            }
            if (!$.trim($txt.val())) { fieldError($txt, 'Escribí qué pasó o qué se hizo.'); ok = false; }
            if (!ok) { e.preventDefault(); $('html,body').animate({scrollTop: $('.has-error').first().offset().top - 90}, 200); }
        });
        $('#bit-group').select2({theme: 'bootstrap', width: '100%', placeholder: '—', allowClear: true});
    });
</script>
