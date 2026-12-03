<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuerza en backend la bandera `ilustracion_mastografia_enabled` (encendida por omisión, decisión
 * del responsable del producto del 2026-11-20): apagada, todas las rutas de la ilustración para paciente devuelven 404
 * aunque se invoquen directamente. No basta con ocultar la pestaña.
 */
class EnsureIlustracionEnabled
{
    public const FLAG = 'ilustracion_mastografia_enabled';

    /** Valor si el ajuste aún no existe (instalación nueva antes de correr los seeders). */
    public const DEFAULT = true;

    public static function enabled(): bool
    {
        return (bool) Setting::get(self::FLAG, self::DEFAULT);
    }

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(self::enabled(), 404);

        return $next($request);
    }
}
