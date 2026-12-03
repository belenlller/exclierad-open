<?php

namespace App\Http\Middleware;

use App\Domain\Access\AccessPolicy;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Matriz 2, renglón 5: si la cuenta inició sesión en otro equipo (o en el mismo), esta sesión, la anterior,
 * se cierra en su siguiente petición y la nueva sigue. Cierra solo este equipo (logoutCurrentDevice): un
 * logout normal cambiaría el token «recordarme» y sacaría también a la sesión nueva.
 */
class EnforceSingleSession
{
    public const MESSAGE = 'Tu sesión se cerró porque tu cuenta inició sesión en otro equipo.';

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();
        if ($user instanceof User && AccessPolicy::replaced($request, $user)) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            AccessPolicy::audit($user->id, 'SESSION_REPLACED', 'Sesión anterior cerrada: la cuenta inició sesión en otro equipo.', $request);

            if ($request->expectsJson()) {
                return response()->json(['message' => self::MESSAGE], 401);
            }

            return redirect('/')->with('status', self::MESSAGE);
        }

        return $next($request);
    }
}
