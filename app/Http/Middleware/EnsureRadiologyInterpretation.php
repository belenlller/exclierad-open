<?php

namespace App\Http\Middleware;

use App\Support\Terms;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Captura de la interpretación radiológica (Procedimientos: bandeja, editor, aprobación, dictado y apoyo
 * IA). En un centro cuyo perfil de terminología oculta «Procedimientos» (hemodiálisis: la nota de la
 * sesión vive en /hemodialisis) esas rutas responden 404 aunque se invoquen directamente. Los PDF ya
 * emitidos y la cancelación del estudio no pasan por aquí.
 */
class EnsureRadiologyInterpretation
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(in_array('menu.interpretaciones', Terms::hiddenViews(), true), 404);

        return $next($request);
    }
}
