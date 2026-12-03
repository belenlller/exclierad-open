<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Selector global de unidad (barra superior): guarda la selección en sesión ('' = todas) y
 * ApplyActiveBranch la aplica en cada GET. Solo se acepta una unidad sobre la que la persona puede
 * actuar: quien no ve todas solo puede activar la suya (403 si intenta otra). Una unidad inactiva (sede
 * histórica) se puede elegir para CONSULTAR; las altas la rechazan por su cuenta.
 */
class ActiveBranchController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists(Branch::class, 'id')],
        ]);
        $user = $request->user();

        $branchId = $data['branch_id'] ?? null;
        if ($branchId !== null) {
            abort_unless($user->canActInBranch((int) $branchId), 403, 'No tienes acceso a esa unidad.');
        } else {
            // «Todas» solo existe para quien ve todas; para los demás equivale a su unidad.
            abort_unless($user->seesAllBranches() || $user->branch_id !== null, 403);
        }

        $request->session()->put('active_branch_id', (string) ($branchId ?? ''));

        return back();
    }
}
