<?php

namespace App\Http\Middleware;

use App\Enums\BranchModule;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `branch.module:<módulo>`: las rutas de un módulo apagado en la unidad de la persona responden 404,
 * aunque se invoquen directamente (no basta con ocultar el menú). Quien ve todas las unidades pasa;
 * para ella, los datos de una unidad sin el módulo se protegen en el controlador.
 */
class EnsureBranchModule
{
    public function handle(Request $request, Closure $next, string $module): Response
    {
        $user = $request->user();
        abort_if($user instanceof User && ! $user->hasBranchModule(BranchModule::from($module)), 404);

        return $next($request);
    }
}
