<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Unidad activa del selector global de la barra (guardada en sesión). Tomado de otro sistema de la familia.
 *
 * El selector guarda la unidad elegida en session('active_branch_id') ('' = todas). Este
 * middleware la fusiona como `branch_id` en cada GET que no lo trae, así todos los listados que
 * filtran con User::scopedBranch($request->input('branch_id')) respetan la selección sin tocarse,
 * y la selección sobrevive a la navegación.
 *
 * Solo GET: las altas (POST/PUT) declaran su unidad y el servidor la valida con canActInBranch;
 * nunca se inyecta una unidad en un alta. La sesión no abre nada: scopedBranch sigue forzando la
 * unidad propia de quien no ve todas.
 */
class ApplyActiveBranch
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $request->isMethod('GET') && $request->hasSession()) {
            if ($request->has('branch_id')) {
                // Un ?branch_id explícito (enlace directo, filtro de un reporte) gana y se vuelve la
                // selección activa de quien puede ver todas.
                if ($user->seesAllBranches()) {
                    $request->session()->put('active_branch_id', (string) $request->input('branch_id'));
                }
            } else {
                $active = $request->session()->get('active_branch_id');
                if ($active !== null) {
                    $request->merge(['branch_id' => $active]);
                }
            }
        }

        return $next($request);
    }
}
