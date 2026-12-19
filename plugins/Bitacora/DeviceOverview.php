<?php

// SPDX-License-Identifier: GPL-3.0-or-later
// Copyright (c) 2026 Alma Creativa

namespace App\Plugins\Bitacora;

use App\Plugins\Bitacora\Support\Incidents;
use App\Plugins\Hooks\DeviceOverviewHook;

// Panel en la ficha del equipo: sus incidencias (abiertas primero).
class DeviceOverview extends DeviceOverviewHook
{
    public function authorize(\Illuminate\Contracts\Auth\Authenticatable $user, \App\Models\Device $device): bool
    {
        return $user->can('global-read');
    }

    public function data(\App\Models\Device $device): array
    {
        try {
            $incidents = Incidents::deEquipo($device->device_id);
        } catch (\Throwable) {
            $incidents = [];
        }

        return [
            'title' => 'Bitácora de incidencias',
            'device' => $device,
            'incidents' => $incidents,
        ];
    }
}
