<?php

namespace App\Http\Controllers\Matriz2;

use App\Domain\Access\AccessPolicy;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Configuración › Módulos del sistema › Seguridad de acceso (matriz 2, renglones 5 y 8): sesión única por
 * cuenta y vencimiento de la contraseña. Solo el Administrador; cada cambio queda en audit_log.
 */
class AccessPolicyController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        abort_unless(Gate::allows('es-admin'), 403);
        $data = $request->validate([
            'single_session' => ['required', 'boolean'],
            'password_max_age_days' => ['required', 'integer', 'min:0', 'max:730'],
        ]);
        $before = AccessPolicy::forSettings();
        Setting::set(AccessPolicy::SINGLE_SESSION, (bool) $data['single_session']);
        Setting::set(AccessPolicy::PASSWORD_MAX_AGE, (int) $data['password_max_age_days']);
        $after = AccessPolicy::forSettings();

        if ($before !== $after) {
            AccessPolicy::audit($request->user()->id, 'ACCESS_POLICY_UPDATED', sprintf(
                'Seguridad de acceso: sesión única %s; vencimiento de contraseña %s.',
                $after['single_session'] ? 'encendida' : 'apagada',
                $after['password_max_age_days'] ? $after['password_max_age_days'].' días' : 'sin vencimiento',
            ), $request);
        }

        return back()->with('success', 'Seguridad de acceso actualizada.');
    }
}
