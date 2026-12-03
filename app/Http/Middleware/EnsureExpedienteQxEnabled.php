<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuerza en backend el feature flag `expediente_qx_enabled`: si el Expediente Clínico
 * Quirúrgico (notas de ingreso/preop/postop, evoluciones y recetas en /interpretations)
 * está desactivado en Configuración del Sistema, sus rutas devuelven 404 aunque se
 * invoquen directamente. No basta con ocultar las pestañas.
 */
class EnsureExpedienteQxEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) Setting::get('expediente_qx_enabled', false), 404);

        return $next($request);
    }
}
