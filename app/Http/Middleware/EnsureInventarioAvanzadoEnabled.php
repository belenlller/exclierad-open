<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuerza en backend el feature flag `inventario_avanzado_enabled`: si el Inventario avanzado
 * (almacenes, lotes/caducidades, órdenes de compra y proveedores) está desactivado, sus rutas
 * devuelven 404 aunque se invoquen directamente. No basta con ocultar las pestañas.
 */
class EnsureInventarioAvanzadoEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) Setting::get('inventario_avanzado_enabled', false), 404);

        return $next($request);
    }
}
