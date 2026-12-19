<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

namespace App\Plugins\Bitacora;

use App\Models\User;
use App\Plugins\Bitacora\Support\Permisos;
use App\Plugins\Hooks\SettingsHook;

// Ajustes del plugin (solo administradores de plugins): quiénes registran sin ser administradores.
class Settings extends SettingsHook
{
    public function data(array $settings): array
    {
        // LibreNMS llama dos veces a data(): la segunda, con lo que devolvió la primera
        if (array_key_exists('usuarios', $settings)) {
            return $settings;
        }
        $operadores = Permisos::ids($settings);
        $usuarios = [];
        $siempre = [];
        foreach (User::orderBy('username')->get() as $u) {
            if ($u->can('plugin.admin')) {
                $siempre[] = $u->username;
            } elseif ($u->can('global-read') || in_array((int) $u->user_id, $operadores, true)) {
                $usuarios[] = ['id' => (int) $u->user_id, 'nombre' => $u->username, 'real' => (string) $u->realname,
                    'marcado' => in_array((int) $u->user_id, $operadores, true), 'lee' => (bool) $u->can('global-read')];
            }
        }

        return ['settings' => $settings, 'usuarios' => $usuarios, 'siempre' => $siempre];
    }
}
