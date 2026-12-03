<?php

namespace App\Http\Middleware;

use App\Support\ViewAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuerza en backend el control de vistas por usuario/rol: si la vista está apagada para el
 * usuario (override, plantilla de rol o flag global), la ruta devuelve 404. Uso: `view:menu.agenda`.
 * Se monta SOBRE los Gates por rol (defensa en profundidad).
 */
class EnsureViewAllowed
{
    public function handle(Request $request, Closure $next, string $viewKey): Response
    {
        abort_unless(ViewAccess::allows($request->user(), $viewKey), 404);

        return $next($request);
    }
}
