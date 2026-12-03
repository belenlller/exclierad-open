<?php

namespace App\Http\Controllers\Referente;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Doctor;
use App\Models\Setting;
use App\Models\User;
use App\Support\ReferrerImaging;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Configuración › Sistema: el administrador enciende o apaga para el centro el acceso de los médicos
 * referentes a las imágenes de sus estudios, y lo retira o devuelve a un médico en particular. Cada
 * cambio queda en la bitácora. Rutas con `can:es-admin`.
 */
class ReferrerImagingSettingsController extends Controller
{
    /** Lo que necesita la tarjeta de Configuración (solo se manda al administrador). */
    public static function forSettings(): array
    {
        $users = User::query()->where('role', UserRole::DOCTOR)->orderBy('name')
            ->get(['id', 'name', 'active', 'doctor_id', 'referrer_imaging_revoked_at']);
        $doctors = Doctor::whereIn('id', $users->pluck('doctor_id')->filter())->pluck('name', 'id');

        return [
            'enabled' => ReferrerImaging::centerEnabled(),
            'users' => $users
                ->map(fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'active' => (bool) $u->active,
                    'doctor' => $u->doctor_id ? $doctors->get($u->doctor_id) : null,
                    'revoked' => $u->referrer_imaging_revoked_at !== null,
                ])->values()->all(),
        ];
    }

    /** PUT /configuracion/referente-imagenes: interruptor del centro. */
    public function center(Request $request): RedirectResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $enabled = (bool) $data['enabled'];
        $before = ReferrerImaging::centerEnabled();
        Setting::set(ReferrerImaging::SETTING, $enabled);

        ReferrerImaging::record($request, $request->user(), ReferrerImaging::ACTION_SETTING, null, null,
            $enabled ? 'Imágenes para médicos referentes: activado en el centro' : 'Imágenes para médicos referentes: desactivado en el centro',
            ['before' => $before, 'after' => $enabled]);

        return back()->with('success', $enabled
            ? 'Los médicos referentes ya pueden ver las imágenes de los estudios que enviaron.'
            : 'Los médicos referentes ya no ven imágenes; siguen consultando sus informes aprobados.');
    }

    /** PUT /configuracion/usuarios/{user}/referente-imagenes: retirar o devolver el acceso a un médico. */
    public function user(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->role === UserRole::DOCTOR, 422, 'Solo aplica a cuentas de médico referente.');
        $data = $request->validate(['revoked' => ['required', 'boolean']]);
        $revoked = (bool) $data['revoked'];

        $user->forceFill(['referrer_imaging_revoked_at' => $revoked ? now() : null])->save();

        ReferrerImaging::record($request, $request->user(), ReferrerImaging::ACTION_USER, null, null,
            $revoked ? "Imágenes retiradas al médico referente {$user->name}" : "Imágenes devueltas al médico referente {$user->name}",
            ['target_user_id' => $user->id, 'revoked' => $revoked]);

        return back()->with('success', $revoked
            ? "{$user->name} ya no ve imágenes."
            : "{$user->name} vuelve a ver las imágenes de sus estudios si el centro lo tiene activado.");
    }
}
