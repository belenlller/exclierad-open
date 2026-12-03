<?php

namespace App\Support;

use App\Models\User;

/**
 * Demo público (DEMO_PUBLICO=true): una instalación abierta a cualquier visitante por los accesos rápidos sin
 * contraseña (DemoAccess::PROFILES). Esos perfiles son cuentas demo (users.is_demo) y cualquier visitante anónimo
 * entra con ellas, así que todo lo que gastan en disco, CPU o memoria se acota a tamaños de demostración
 * (config/demo.php, `publico_limites`; UsageLimits). Revisión de seguridad 2.0, B2.
 *
 * Segunda revisión: el perfil «Dirección» es Administrador y podía dar de alta una cuenta normal, sin topes, o
 * declarar la base en vivo para todos. Por eso, con el demo público encendido, toda cuenta es visitante salvo
 * los administradores reales que la instalación nombra en DEMO_PUBLICO_ADMINS (vacía por omisión): a las demás
 * les aplican los topes y el candado de cuentas y configuración (DemoPublicoBloqueaConfiguracion).
 *
 * No quita los accesos por perfiles (decisión de producto). Apagado por omisión: una instalación con datos
 * reales nunca lo enciende.
 */
final class PublicDemo
{
    public static function enabled(): bool
    {
        return (bool) config('demo.publico', false);
    }

    /** ¿Los topes y el candado del demo público aplican a esta cuenta? (encendido y la cuenta no es admin real) */
    public static function appliesTo(?User $user): bool
    {
        return self::enabled() && $user !== null && ! self::isRealAdmin($user);
    }

    /**
     * ¿Es uno de los administradores reales de DEMO_PUBLICO_ADMINS? Se compara el usuario (`username`), que
     * ninguna cuenta cambia por sí misma (el perfil solo cambia el correo) y que el candado protege. Una cuenta
     * demo nunca lo es, aunque alguien la anote en la lista.
     */
    public static function isRealAdmin(User $user): bool
    {
        if ((bool) $user->is_demo || ! is_string($user->username) || trim($user->username) === '') {
            return false;
        }
        $admins = array_map(fn ($u) => mb_strtolower(trim((string) $u)), (array) config('demo.publico_admins', []));

        return in_array(mb_strtolower(trim($user->username)), $admins, true);
    }
}
