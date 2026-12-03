<?php

namespace App\Support;

use App\Enums\BranchModule;
use App\Enums\UserRole;
use App\Models\RoleViewSetting;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserViewOverride;
use Illuminate\Support\Facades\Gate;

/**
 * Resuelve la VISIBILIDAD y las CAPACIDADES (ver/crear/editar/eliminar) de cada vista para un
 * usuario, combinando: flag GLOBAL · override del USUARIO · plantilla del ROL · línea base (gate).
 *
 *   efectivo(cap) = globalOk AND ( override ?? plantilla ?? baseline(cap) ) AND verEfectivo
 *
 * - El ADMIN ve/puede todo lo globalmente activo.
 * - Vistas SENSIBLES: no escalan (override solo puede ocultar/restringir).
 * - crear/editar/eliminar requieren además poder VER la vista.
 */
class ViewAccess
{
    /** Mapa key => bool de VISIBILIDAD (ver). Compatibilidad con el menú y las pestañas. */
    public static function for(?User $user): array
    {
        $caps = self::capabilities($user);

        return array_map(fn ($c) => (bool) ($c['ver'] ?? false), $caps);
    }

    /** Mapa key => { ver, crear, editar, eliminar } (solo las capacidades soportadas). */
    public static function capabilities(?User $user): array
    {
        if (! $user) {
            return [];
        }

        $isAdmin = ($user->role?->value ?? $user->role) === UserRole::ADMIN->value;
        $roleVal = $user->role?->value ?? (int) $user->role;
        $soloCaptura = $roleVal === UserRole::CAPTURISTA->value;

        $roleSettings = RoleViewSetting::where('role', $roleVal)->get()
            ->keyBy(fn ($r) => $r->view_key . '|' . $r->capability);
        $userOverrides = UserViewOverride::where('user_id', $user->id)->get()
            ->keyBy(fn ($r) => $r->view_key . '|' . $r->capability);

        $out = [];
        foreach (ViewRegistry::all() as $def) {
            $key = $def['key'];
            // `feature_default`: valor de la bandera si aún no existe en settings (por omisión, apagada).
            $globalOk = $def['feature'] === null || (bool) Setting::get($def['feature'], $def['feature_default'] ?? false);

            $supported = ViewRegistry::capsFor($key);
            $caps = [];
            // Vistas con `write_gate`: sin ese gate solo se consultan (ni plantilla ni override lo abren).
            $writeOk = empty($def['write_gate']) || Gate::forUser($user)->allows($def['write_gate']);

            // VER primero (las demás capacidades dependen de él).
            $gateOk = $def['gate'] === null || Gate::forUser($user)->allows($def['gate']);
            // `off_by_default`: la línea base es «apagada»; una plantilla u override la enciende, pero
            // nunca a quien no tiene el gate (PA-15).
            $verBaseline = $gateOk && empty($def['off_by_default']);
            $ver = self::resolve($key, 'ver', $verBaseline, $def, $globalOk, $isAdmin, $verBaseline, $roleSettings, $userOverrides);
            // BX-26: al Capturista ninguna plantilla ni override le muestra lo que su gate no permite
            // (Procedimientos y Biopsias), aunque la ruta igual respondería 403.
            if (! empty($def['off_by_default']) || $soloCaptura) {
                $ver = $ver && $gateOk;
            }
            $caps['ver'] = $ver;

            foreach ($supported as $cap) {
                if ($cap === 'ver') {
                    continue;
                }
                $baseline = match ($cap) {
                    'crear' => $verBaseline, // si puede ver el módulo, por defecto puede agregar
                    'editar' => Gate::forUser($user)->allows('editar'),
                    'eliminar' => Gate::forUser($user)->allows('eliminar'),
                    default => false,
                };
                $val = self::resolve($key, $cap, $baseline, $def, $globalOk, $isAdmin, $verBaseline, $roleSettings, $userOverrides);
                // BX-22: el Capturista solo da de alta; ninguna plantilla ni override le abre editar/eliminar.
                if ($soloCaptura && $cap !== 'crear') {
                    $val = false;
                }
                $caps[$cap] = $val && $ver && $writeOk; // no se puede crear/editar/eliminar lo que no se ve
            }

            $out[$key] = $caps;
        }

        // Vistas que no existen en este tipo de centro (terminología de la instancia, BM-06): apagadas para todos.
        foreach (Terms::hiddenViews() as $key) {
            if (isset($out[$key])) {
                $out[$key] = array_map(fn () => false, $out[$key]);
            }
        }

        return self::applyBranchModules($user, $out);
    }

    /**
     * 4.ª capa: módulos por unidad (`branches.modules`). Quien no ve todas las unidades pierde las vistas de
     * los módulos apagados en SU unidad. Se aplica al final, con el «Ver todas» ya resuelto, para no volver
     * a entrar aquí desde User::seesAllBranches().
     *
     * @param  array<string, array<string, bool>>  $out
     * @return array<string, array<string, bool>>
     */
    private static function applyBranchModules(User $user, array $out): array
    {
        if (($out['scope.todas_unidades']['ver'] ?? false) || $user->branch_id === null || ! $user->branch) {
            return $out;
        }

        foreach ($out as $key => $caps) {
            $module = BranchModule::forView($key);
            if ($module && ! $user->branch->hasModule($module)) {
                $out[$key] = array_map(fn () => false, $caps);
            }
        }

        return $out;
    }

    /** Resuelve una (vista, capacidad). */
    private static function resolve(string $key, string $cap, bool $baseline, array $def, bool $globalOk, bool $isAdmin, bool $verBaseline, $roleSettings, $userOverrides): bool
    {
        if (! $globalOk) {
            return false;
        }
        if ($isAdmin) {
            return true;
        }

        $k = $key . '|' . $cap;
        $choice = $userOverrides->has($k)
            ? (bool) $userOverrides->get($k)->enabled
            : ($roleSettings->has($k) ? (bool) $roleSettings->get($k)->enabled : $baseline);

        // Sensible: no escala (override/plantilla solo puede restringir respecto al rol).
        if (! empty($def['sensitive'])) {
            $choice = $choice && $verBaseline;
        }

        return $choice;
    }

    /** ¿El usuario puede VER una vista? */
    public static function allows(?User $user, string $key): bool
    {
        return (bool) (self::for($user)[$key] ?? false);
    }

    /** ¿El usuario tiene una CAPACIDAD concreta sobre una vista? */
    public static function allowsCap(?User $user, string $key, string $cap): bool
    {
        return (bool) (self::capabilities($user)[$key][$cap] ?? false);
    }
}
