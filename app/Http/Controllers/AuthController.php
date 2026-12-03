<?php

namespace App\Http\Controllers;

use App\Domain\Ldap\DirectoryLoginResult;
use App\Domain\Ldap\DirectoryUserSync;
use App\Enums\UserRole;
use App\Models\User;
use App\Support\DemoAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    /**
     * Pantalla de aterrizaje según el rol. Evita el 403 de mandar a todos a /main
     * (que Médico y Técnico no podían ver). Cada rol cae en una pantalla que SÍ puede abrir.
     */
    private function homeFor(?User $user): string
    {
        // Todos los usuarios entran al TABLERO (/dashboard) por defecto; desde ahí ven sus KPIs y
        // navegan con el menú lateral (decisión de producto 2026-06-25). $user se conserva por si a futuro
        // se quiere un landing por rol.
        return '/dashboard';
    }

    /**
     * Show the login form.
     */
    public function showLoginForm(): Response|RedirectResponse
    {
        if (Auth::check()) {
            return redirect($this->homeFor(Auth::user()));
        }

        return Inertia::render('Auth/Login', [
            // Accesos rápidos de demostración resueltos en el servidor: key, puesto y descripción.
            // Vacío con la base en vivo o con los accesos apagados. Nunca correos ni contraseñas.
            'demoProfiles' => DemoAccess::profilesForLogin(),
            // Demo público: perfil con el que entra el botón «Entrar al demo» (DEMO_PUBLICO_PERFIL).
            'demoRecommended' => \App\Support\PublicDemo::enabled() ? (string) config('demo.publico_perfil', 'direccion') : null,
        ]);
    }

    /**
     * Handle authentication attempt.
     */
    public function login(Request $request)
    {
        // «Usuario o correo electrónico» en un solo campo (`login`; `email` se sigue aceptando): con @
        // se busca por correo; sin @, por usuario. Muchas cuentas no tienen correo real.
        $data = $request->validate([
            'login' => ['required_without:email', 'nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ], [
            'login.required_without' => 'Escribe tu usuario o tu correo electrónico.',
        ]);
        $identifier = trim((string) ($data['login'] ?? $data['email']));
        $credentials = [
            str_contains($identifier, '@') ? 'email' : 'username' => $identifier,
            'password' => $data['password'],
        ];

        // Directorio LDAP o AD (docs/LDAP.md), apagado por omisión. Con LDAP_ENABLED, una cuenta del
        // directorio, o un usuario que aún no existe aquí, se valida contra el directorio. Una cuenta
        // local (incluido el administrador de emergencia) sigue entrando con su contraseña: el directorio
        // nunca toma una cuenta local. Mismo limitador de intentos (`throttle:login`) y misma bitácora.
        $local = User::where(str_contains($identifier, '@') ? 'email' : 'username', $identifier)->first();
        if (DirectoryUserSync::enabled() && ($local === null || $local->isDirectoryAccount())) {
            return $this->loginWithDirectory($request, $identifier, $data['password']);
        }

        // Con la base en vivo (clinic_live) una cuenta demo no entra ni con la contraseña correcta, y una
        // cuenta desactivada (users.active = false) nunca entra: así quedan, p. ej., las cuentas que el
        // sistema anterior tenía deshabilitadas, que llegan con su contraseña de siempre.
        // El callback solo corre si las credenciales ya son válidas; la respuesta es la misma que la
        // de un fallo normal (no revela que la cuenta existe), pero audit_log distingue el motivo.
        $blockedDemo = false;
        $inactive = false;
        $directory = false;
        $ok = Auth::attemptWhen($credentials, function (User $user) use (&$blockedDemo, &$inactive, &$directory) {
            $blockedDemo = DemoAccess::blocksLogin($user);
            $inactive = ! $user->active;
            // Una cuenta del directorio nunca entra con contraseña local (la suya es aleatoria).
            $directory = $user->isDirectoryAccount();

            $allowed = ! $blockedDemo && ! $inactive && ! $directory;
            // Matriz 2, renglón 5: sesión única. Marca nueva antes de entrar; la sesión anterior se cierra sola.
            if ($allowed) {
                \App\Domain\Access\AccessPolicy::rotate($user);
            }

            return $allowed;
        }, $request->boolean('remember'));

        if ($ok) {
            $request->session()->regenerate();
            \App\Domain\Access\AccessPolicy::bind($request, Auth::user());

            // Store audit log for successful login
            \App\Models\AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'LOGIN_SUCCESS',
                'description' => 'Usuario inició sesión exitosamente.',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return redirect()->intended($this->homeFor(Auth::user()));
        }

        // Store audit log for failed login attempt
        \App\Models\AuditLog::create([
            'action' => $blockedDemo ? 'LOGIN_BLOCKED_DEMO' : ($inactive ? 'LOGIN_BLOCKED_INACTIVE' : ($directory ? 'LOGIN_BLOCKED_DIRECTORY' : 'LOGIN_FAILED')),
            'description' => match (true) {
                $blockedDemo => 'Cuenta de demostración bloqueada (base en vivo): ' . $identifier,
                $inactive => 'Cuenta desactivada: ' . $identifier,
                $directory => 'Cuenta del directorio LDAP con el directorio apagado: ' . $identifier,
                default => 'Intento fallido de inicio de sesión para: ' . $identifier,
            },
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->withErrors([
            'login' => 'Las credenciales proporcionadas no coinciden con nuestros registros.',
        ])->onlyInput('login');
    }

    /**
     * Acceso por directorio LDAP o AD (DirectoryUserSync). Mismo mensaje genérico ante cualquier
     * fallo; el motivo queda en audit_log con el mismo formato que el acceso local.
     */
    private function loginWithDirectory(Request $request, string $identifier, string $password)
    {
        // Límite por cuenta, sin importar la IP (revisión de seguridad 2.0, I2): cada intento es un bind real
        // contra el directorio, y 5 contraseñas malas por minuto desde varias IP bloquearían la cuenta
        // institucional en Active Directory (Windows, correo). Por debajo del umbral de bloqueo del hospital.
        $key = DirectoryUserSync::attemptsKey($identifier);
        $max = max(1, (int) config('ldap.max_failed_per_account', 3));
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($key, $max)) {
            \App\Models\AuditLog::create([
                'action' => 'LOGIN_LDAP_THROTTLED',
                'description' => 'Demasiados intentos fallidos para la cuenta del directorio: '.$identifier,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return back()->withErrors([
                'login' => 'Demasiados intentos fallidos con este usuario. Intenta de nuevo en '
                    .max(1, (int) ceil(\Illuminate\Support\Facades\RateLimiter::availableIn($key) / 60)).' minutos.',
            ])->onlyInput('login');
        }

        $context = ['ip' => $request->ip(), 'ua' => $request->userAgent()];
        $result = app(DirectoryUserSync::class)->attempt($identifier, $password, $context);
        $blockedDemo = $result->user !== null && DemoAccess::blocksLogin($result->user);
        if ($result->status === DirectoryLoginResult::INVALID) {
            \Illuminate\Support\Facades\RateLimiter::hit($key, max(1, (int) config('ldap.failed_window_minutes', 15)) * 60);
        } elseif ($result->ok()) {
            // Como el contador de AD, un acceso correcto lo reinicia.
            \Illuminate\Support\Facades\RateLimiter::clear($key);
        }

        if ($result->ok() && ! $blockedDemo) {
            \App\Domain\Access\AccessPolicy::rotate($result->user);
            Auth::login($result->user, $request->boolean('remember'));
            $request->session()->regenerate();
            \App\Domain\Access\AccessPolicy::bind($request, $result->user);

            \App\Models\AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'LOGIN_SUCCESS',
                'description' => 'Usuario inició sesión exitosamente (directorio LDAP).',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return redirect()->intended($this->homeFor(Auth::user()));
        }

        [$action, $why] = match (true) {
            $blockedDemo => ['LOGIN_BLOCKED_DEMO', 'Cuenta de demostración bloqueada (base en vivo)'],
            $result->status === DirectoryLoginResult::DISABLED => ['LOGIN_BLOCKED_INACTIVE', 'Cuenta desactivada (directorio LDAP)'],
            $result->status === DirectoryLoginResult::NO_GROUP => ['LOGIN_LDAP_NO_GROUP', 'Sin grupo mapeado en el directorio LDAP'],
            $result->status === DirectoryLoginResult::CONFLICT => ['LOGIN_LDAP_CONFLICT', 'Conflicto con una cuenta existente (directorio LDAP, '.$result->detail.')'],
            $result->status === DirectoryLoginResult::UNAVAILABLE => ['LOGIN_LDAP_UNAVAILABLE', 'Directorio LDAP no disponible ('.$result->detail.')'],
            default => ['LOGIN_FAILED', 'Intento fallido de inicio de sesión (directorio LDAP)'],
        };
        \App\Models\AuditLog::create([
            'action' => $action,
            'description' => $why.' para: '.$identifier,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->withErrors([
            'login' => 'Las credenciales proporcionadas no coinciden con nuestros registros.',
        ])->onlyInput('login');
    }

    /**
     * Handle logout.
     */
    public function logout(Request $request)
    {
        $userId = Auth::id();

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($userId) {
            \App\Models\AuditLog::create([
                'user_id' => $userId,
                'action' => 'LOGOUT',
                'description' => 'Usuario cerró sesión.',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        return redirect('/');
    }
}
