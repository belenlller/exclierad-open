<?php

namespace App\Domain\Access;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Política de acceso del personal (matriz 2, renglones 5, 7 y 8).
 *
 *  - Sesión única (renglón 5): cada inicio de sesión cambia `users.session_token` y lo guarda en la sesión;
 *    la sesión anterior, en otro equipo o en el mismo, ya no coincide y se cierra en su siguiente petición
 *    (EnforceSingleSession). También cambia el token «recordarme», para que la cookie del equipo anterior no
 *    vuelva a abrir sesión. Ajuste `auth_single_session` (encendido por omisión). Las cuentas de demostración
 *    no la llevan: varias personas usan el mismo acceso rápido a la vez.
 *  - Credenciales ASCII (renglón 7): usuario y contraseña solo con caracteres ASCII imprimibles.
 *  - Vencimiento de la contraseña (renglón 8): ajuste `password_max_age_days` (0 = no vence). Vencida, el
 *    sistema solo deja cambiarla (RequirePasswordChange). No aplica a cuentas del directorio (su contraseña
 *    vive en el directorio) ni a las de demostración.
 */
final class AccessPolicy
{
    public const SINGLE_SESSION = 'auth_single_session';

    public const PASSWORD_MAX_AGE = 'password_max_age_days';

    /** Clave de la sesión donde vive la marca de la sesión vigente. */
    public const SESSION_KEY = 'access.session_token';

    /** Usuario: letras sin acento, números, punto, guion y guion bajo. */
    public const USERNAME_REGEX = '/^[A-Za-z0-9._-]+$/';

    /** Contraseña: ASCII imprimible sin espacios (del 0x21 al 0x7E). */
    public const PASSWORD_REGEX = '/^[\x21-\x7E]+$/';

    public static function singleSessionEnabled(): bool
    {
        return (bool) Setting::get(self::SINGLE_SESSION, true);
    }

    public static function passwordMaxAgeDays(): int
    {
        return max(0, (int) Setting::get(self::PASSWORD_MAX_AGE, 0));
    }

    public static function appliesTo(User $user): bool
    {
        return ! $user->is_demo;
    }

    /**
     * Antes de iniciar sesión (credenciales ya válidas): marca nueva de sesión y token «recordarme» nuevo. El
     * guard usa el token que dejamos aquí al poner la cookie, así que solo el equipo nuevo queda recordado.
     */
    public static function rotate(User $user): void
    {
        if (! self::singleSessionEnabled() || ! self::appliesTo($user)) {
            return;
        }
        $user->forceFill(['session_token' => Str::random(60), 'remember_token' => Str::random(60)])->saveQuietly();
    }

    /** Después de regenerar la sesión: la sesión nueva lleva la marca vigente de la cuenta. */
    public static function bind(Request $request, User $user): void
    {
        if ($user->session_token !== null) {
            $request->session()->put(self::SESSION_KEY, $user->session_token);
        }
    }

    /**
     * ¿Esta sesión fue reemplazada por un inicio de sesión más reciente? Una sesión abierta por la cookie
     * «recordarme» adopta la marca (la cookie vieja ya no sirve: rotate() cambió el token).
     */
    public static function replaced(Request $request, User $user): bool
    {
        if (! self::singleSessionEnabled() || ! self::appliesTo($user) || $user->session_token === null) {
            return false;
        }
        $mine = $request->session()->get(self::SESSION_KEY);
        if ($mine === null && auth('web')->viaRemember()) {
            self::bind($request, $user);

            return false;
        }

        return ! is_string($mine) || ! hash_equals($user->session_token, $mine);
    }

    /** ¿Debe cambiar su contraseña antes de seguir? */
    public static function passwordExpired(User $user): bool
    {
        $days = self::passwordMaxAgeDays();
        if ($days === 0 || $user->isDirectoryAccount() || ! self::appliesTo($user)) {
            return false;
        }
        $since = $user->password_changed_at ?? $user->created_at;

        return $since === null || $since->copy()->addDays($days)->lessThanOrEqualTo(Carbon::now());
    }

    /** Días que le quedan a la contraseña (null si no vence). */
    public static function passwordDaysLeft(User $user): ?int
    {
        $days = self::passwordMaxAgeDays();
        if ($days === 0 || $user->isDirectoryAccount() || ! self::appliesTo($user)) {
            return null;
        }
        $since = $user->password_changed_at ?? $user->created_at ?? Carbon::now();

        return max(0, (int) ceil(Carbon::now()->diffInDays($since->copy()->addDays($days), false)));
    }

    /** @return list<mixed> reglas del usuario (renglón 7) */
    public static function usernameRules(): array
    {
        return ['regex:'.self::USERNAME_REGEX];
    }

    /** @return list<mixed> reglas de la contraseña (renglón 7) */
    public static function passwordRules(): array
    {
        return ['regex:'.self::PASSWORD_REGEX];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'username.regex' => 'El usuario solo lleva letras sin acento, números, punto, guion o guion bajo (ASCII).',
            'password.regex' => 'La contraseña solo lleva letras sin acento, números y signos del teclado (ASCII), sin espacios.',
        ];
    }

    /** @return array{single_session: bool, password_max_age_days: int} */
    public static function forSettings(): array
    {
        return ['single_session' => self::singleSessionEnabled(), 'password_max_age_days' => self::passwordMaxAgeDays()];
    }

    public static function audit(?int $userId, string $action, string $description, ?Request $request = null): void
    {
        AuditLog::create([
            'user_id' => $userId,
            'action' => $action,
            'description' => $description,
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
        ]);
    }
}
