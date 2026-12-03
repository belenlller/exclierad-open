<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Recuperación de contraseña del personal (tabla users) con el password
 * broker NATIVO de Laravel (Password::sendResetLink / Password::reset).
 *
 * Seguridad:
 * - Respuesta SIEMPRE neutra en la solicitud ("si el correo existe...")
 *   para no permitir enumeración de cuentas.
 * - Rutas POST con throttle:6,1 (ver routes/web.php).
 * - Al resetear: nueva remember_token + borrado de sesiones activas del
 *   usuario (driver database) → invalida sesiones viejas en otros equipos.
 * - Eventos registrados en audit_log (append-only, patrón AuthController).
 */
class PasswordResetController extends Controller
{
    /**
     * Formulario de solicitud (correo).
     */
    public function request(): Response
    {
        return Inertia::render('Auth/ForgotPassword');
    }

    /**
     * Envía el link de restablecimiento. Respuesta neutra siempre.
     */
    public function email(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        // El broker decide si envía o no (correo existente, throttle propio);
        // no exponemos el resultado al cliente para evitar enumeración.
        Password::sendResetLink($request->only('email'));

        AuditLog::create([
            'action' => 'PASSWORD_RESET_REQUESTED',
            'description' => 'Solicitud de restablecimiento de contraseña para el correo: ' . $request->input('email'),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('status', 'Si el correo existe en el sistema, enviamos un link para restablecer la contraseña.');
    }

    /**
     * Formulario de nueva contraseña (link del correo: token + email).
     */
    public function reset(Request $request, string $token): Response
    {
        return Inertia::render('Auth/ResetPassword', [
            'token' => $token,
            'email' => (string) $request->query('email', ''),
        ]);
    }

    /**
     * Valida el token y actualiza la contraseña.
     */
    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', 'min:8', ...\App\Domain\Access\AccessPolicy::passwordRules()],
        ], \App\Domain\Access\AccessPolicy::messages() + [
            'password.confirmed' => 'La confirmación de la contraseña no coincide.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) use ($request) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    // Nueva remember_token: invalida cookies "recordarme" viejas.
                    'remember_token' => Str::random(60),
                ])->save();

                // Invalidar sesiones activas previas del usuario en otros
                // dispositivos (SESSION_DRIVER=database).
                if (config('session.driver') === 'database') {
                    DB::table(config('session.table', 'sessions'))
                        ->where('user_id', $user->id)
                        ->delete();
                }

                event(new PasswordReset($user));

                AuditLog::create([
                    'user_id' => $user->id,
                    'action' => 'PASSWORD_RESET_SUCCESS',
                    'description' => 'Contraseña restablecida vía link de recuperación; sesiones previas invalidadas.',
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            }
        );

        if ($status === Password::PasswordReset) {
            return redirect()->route('login')
                ->with('status', 'Tu contraseña fue restablecida. Inicia sesión con la nueva contraseña.');
        }

        AuditLog::create([
            'action' => 'PASSWORD_RESET_FAILED',
            'description' => 'Intento fallido de restablecimiento (token inválido/expirado) para el correo: ' . $request->input('email'),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->withErrors([
            'email' => 'El link de restablecimiento es inválido o ya expiró. Solicita uno nuevo.',
        ])->onlyInput('email');
    }
}
