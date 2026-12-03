<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cierra las sesiones de una cuenta del portal abiertas antes de `patient_users.sesiones_desde`
 * (revisión del 29-nov-2026, H2). Esa fecha se fija la primera vez que el dueño comprueba su correo con
 * un código: una sesión que alguien abrió antes con una contraseña que no era suya deja de valer.
 */
class CierraSesionesAnterioresDelPortal
{
    public function handle(Request $request, Closure $next): Response
    {
        $cuenta = Auth::guard('patient')->user();

        if ($cuenta && $cuenta->sesiones_desde
            && (int) $request->session()->get('portal_sesion_desde', 0) < $cuenta->sesiones_desde->getTimestamp()) {
            Auth::guard('patient')->logout();
            $request->session()->forget(['patient_auth_id', 'portal_enlace_patient_id', 'highlight_study_id', 'portal_sesion_desde']);

            return redirect()->route('portal.login')
                ->with('error', 'Por seguridad se cerró esta sesión. Entre de nuevo con un código.');
        }

        return $next($request);
    }
}
