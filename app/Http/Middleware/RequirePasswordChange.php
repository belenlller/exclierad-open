<?php

namespace App\Http\Middleware;

use App\Domain\Access\AccessPolicy;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Matriz 2, renglón 8: con la contraseña vencida (ajuste `password_max_age_days`), lo único que se puede hacer
 * es cambiarla en Configuración › Mi cuenta o salir. No aplica a cuentas del directorio ni de demostración.
 */
class RequirePasswordChange
{
    public const MESSAGE = 'Tu contraseña venció. Cámbiala para seguir usando el sistema.';

    /** Rutas que siguen abiertas con la contraseña vencida. */
    private const ALLOWED = ['settings.index', 'settings.password', 'logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();
        if (! $user instanceof User || ! AccessPolicy::passwordExpired($user)) {
            return $next($request);
        }
        if (in_array($request->route()?->getName(), self::ALLOWED, true)) {
            return $next($request);
        }
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => self::MESSAGE], 403);
        }

        return redirect('/configuracion?tab=cuenta')->with('error', self::MESSAGE);
    }
}
