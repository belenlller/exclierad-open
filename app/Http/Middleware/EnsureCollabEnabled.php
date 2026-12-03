<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** La colaboración en tiempo real viene apagada (COLLAB_ENABLED); apagada, sus rutas responden 404. */
class EnsureCollabEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('colaboracion.enabled'), 404);

        return $next($request);
    }
}
