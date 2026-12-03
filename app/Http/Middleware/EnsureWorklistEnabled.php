<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuerza en backend el feature flag `worklist_enabled` (separación RIS/LIS):
 * si el Worklist está desactivado en Configuración del Sistema, las rutas
 * DICOM/Worklist devuelven 404 aunque alguien las invoque directamente.
 * No basta con ocultar el ítem del menú lateral.
 */
class EnsureWorklistEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) Setting::get('worklist_enabled', true), 404);

        return $next($request);
    }
}
