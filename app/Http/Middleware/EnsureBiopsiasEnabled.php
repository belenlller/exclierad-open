<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuerza en backend la bandera `biopsias_enabled` (por defecto encendida): apagada, todas las
 * rutas del módulo de Biopsias devuelven 404 aunque se invoquen directamente. No basta con
 * ocultar el ítem del menú.
 */
class EnsureBiopsiasEnabled
{
    public const FLAG = 'biopsias_enabled';

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) Setting::get(self::FLAG, true), 404);

        return $next($request);
    }
}
