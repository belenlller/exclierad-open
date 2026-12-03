<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cierra la sesión abierta de una cuenta del personal que quedó inactiva (`users.active = false`), sea local
 * (la desactivó el Administrador) o del directorio LDAP (baja en el directorio, sin grupo mapeado o bloqueo).
 * El login ya rechaza la cuenta inactiva; esto cubre la sesión que estaba abierta en ese momento, en su
 * siguiente petición. Logout también cambia el token «recordarme», así que la cookie deja de servir.
 */
class LogoutInactiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        // `active` es NOT NULL con valor por omisión true: un null en memoria (modelo recién creado sin
        // releer) es una cuenta activa. Solo un false explícito la saca.
        if ($user instanceof User && $user->active === false) {
            $directory = $user->isDirectoryAccount();
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            AuditLog::create([
                'user_id' => $user->id,
                'action' => $directory ? 'USER_DIRECTORY_SESSION_CLOSED' : 'USER_SESSION_CLOSED_INACTIVE',
                'description' => $directory
                    ? 'Sesión cerrada: la cuenta del directorio LDAP está desactivada.'
                    : 'Sesión cerrada: la cuenta está desactivada.',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            $message = 'Tu cuenta está desactivada. Consulta al administrador del sistema.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 401);
            }

            return redirect('/')->with('status', $message);
        }

        return $next($request);
    }
}
