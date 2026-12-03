<?php

namespace App\Http\Middleware;

use App\Support\Hemodialysis;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuerza en backend la bandera de instancia `features.hemodialisis` (FEATURE_HEMODIALISIS en el
 * .env, por defecto apagada): apagada, todas las rutas del módulo responden 404 aunque se invoquen
 * directamente. No basta con ocultar el menú.
 */
class EnsureHemodialisisEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(Hemodialysis::enabled(), 404);

        return $next($request);
    }
}
