<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\DemoAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cierra la sesión de una cuenta DEMO cuando la base ya está en vivo (`clinic_live`).
 * El login ya rechaza a esas cuentas; esto cubre la sesión que estaba abierta (o la cookie de
 * "recordarme") en el momento de declarar la base en vivo. La cuenta no se borra.
 */
class LogoutBlockedDemoAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        if ($user instanceof User && DemoAccess::blocksLogin($user)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'DEMO_SESSION_CLOSED',
                'description' => 'Sesión de cuenta de demostración cerrada: la base está en vivo.',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return redirect('/')->with('status', 'Las cuentas de demostración ya no tienen acceso a este sistema.');
        }

        return $next($request);
    }
}
