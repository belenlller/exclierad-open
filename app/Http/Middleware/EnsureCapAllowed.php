<?php

namespace App\Http\Middleware;

use App\Support\ViewAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuerza una CAPACIDAD (crear/editar/eliminar) sobre una vista. Uso: `cap:menu.catalogos,editar`.
 * 403 si el usuario no la tiene. Se monta sobre los Gates por rol (defensa en profundidad).
 */
class EnsureCapAllowed
{
    public function handle(Request $request, Closure $next, string $viewKey, string $capability): Response
    {
        abort_unless(ViewAccess::allowsCap($request->user(), $viewKey, $capability), 403);

        return $next($request);
    }
}
