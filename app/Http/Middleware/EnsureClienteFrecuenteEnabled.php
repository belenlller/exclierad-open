<?php

namespace App\Http\Middleware;

use App\Domain\Loyalty\Services\LoyaltyService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bandera de instancia `features.cliente_frecuente` (FEATURE_CLIENTE_FRECUENTE, encendida por omisión):
 * apagada, las rutas de la tarjeta de cliente frecuente responden 404 aunque se invoquen directo (BM-07).
 */
class EnsureClienteFrecuenteEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(LoyaltyService::enabled(), 404);

        return $next($request);
    }
}
