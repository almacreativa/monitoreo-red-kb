{{-- SPDX-License-Identifier: GPL-3.0-or-later · Copyright (c) 2026 Alma Creativa --}}
<div style="margin:15px;max-width:720px" id="bit-ajustes">
    <h4>Bitácora: quién puede registrar</h4>
    <p>Los administradores siempre pueden{{ count($siempre) ? ' (' . implode(', ', $siempre) . ')' : '' }}. Marcá a quiénes más habilitar para abrir, anotar y cerrar incidentes.
        No cambia ningún otro permiso de LibreNMS.</p>
    <form method="post">
        @csrf
        <input type="hidden" name="settings[operadores][]" value="">
        @forelse($usuarios as $u)
            <div class="checkbox"><label>
                <input type="checkbox" name="settings[operadores][]" value="{{ $u['id'] }}" @if($u['marcado']) checked @endif>
                {{ $u['nombre'] }}@if($u['real'] !== '') <span class="text-muted">({{ $u['real'] }})</span>@endif
                @if(! $u['lee'])<span class="label label-warning">perdió la lectura global: no puede registrar</span>@endif
            </label></div>
        @empty
            <p class="text-muted">No hay usuarios con lectura global que no sean ya administradores.</p>
        @endforelse
        <p class="text-muted small">Solo aparecen usuarios con lectura global (rol <code>global-read</code>), porque la Bitácora muestra todos los equipos.</p>
        <button type="submit" class="btn btn-primary">Guardar</button>
    </form>
</div>
