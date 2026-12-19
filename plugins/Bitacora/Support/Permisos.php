<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

namespace App\Plugins\Bitacora\Support;

use App\Models\Plugin;
use App\Models\User;

/** Quién puede registrar: administradores de plugins y los operadores elegidos en los ajustes, si además leen todo. */
class Permisos
{
    public static function registrar(?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        if ($user->can('plugin.admin')) {
            return true;
        }
        try {
            $ajustes = (array) (Plugin::where('plugin_name', 'Bitacora')->where('version', 2)->first()?->settings ?? []);
        } catch (\Throwable) {
            return false;
        }

        return in_array((int) $user->user_id, self::ids($ajustes), true) && $user->can('global-read');
    }

    /** @return list<int> user_id de los operadores */
    public static function ids(array $ajustes): array
    {
        $lista = $ajustes['operadores'] ?? [];
        $ids = [];
        foreach (is_array($lista) ? $lista : [] as $v) {
            if (is_int($v) || (is_string($v) && ctype_digit($v))) {
                $ids[] = (int) $v;
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }
}
