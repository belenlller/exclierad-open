<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Matriz 2, renglón 4: «los pacientes no deberán accesar al sistema». Con el interruptor de la instalación
 * apagado (`PATIENT_PORTAL_ENABLED=false`, config `portal.patients_enabled`), todo lo que usa el paciente
 * responde 404: el portal de resultados y su cuenta. Lo del personal y el nodo FHIR no cambian.
 */
class BlockPatientPortal
{
    /** Rutas del paciente (patrones de Request::is). */
    private const PATIENT_PATHS = ['resultados', 'resultados/*', 'portal', 'portal/*'];

    public static function enabled(): bool
    {
        return (bool) config('portal.patients_enabled', true);
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! self::enabled() && $request->is(...self::PATIENT_PATHS)) {
            abort(404);
        }

        return $next($request);
    }
}
