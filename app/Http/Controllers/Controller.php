<?php

namespace App\Http\Controllers;

use App\Enums\BranchModule;
use App\Models\Branch;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\ValidationException;

abstract class Controller
{
    use AuthorizesRequests;

    /**
     * Ámbito por unidad de un dato: quien no puede actuar en esa unidad no lo ve (404, para él no
     * existe) o no lo toca (403). Fuente única: `User::canActInBranch()`.
     */
    protected function ensureBranch(mixed $branchId, int $status = 403): void
    {
        abort_unless($branchId !== null && request()->user()?->canActInBranch($branchId), $status);
    }

    /**
     * El dato cae en una unidad con el módulo apagado (p. ej. cobrar un estudio de una sede sin caja) o en
     * una unidad inactiva (sede histórica: solo consulta): se rechaza como error de formulario, también
     * para quien ve todas.
     *
     * @param  iterable<int|string>|int|string  $branchIds
     */
    protected function ensureBranchModule(iterable|int|string $branchIds, BranchModule $module, string $field = 'branch_id'): void
    {
        $ids = is_iterable($branchIds) ? collect($branchIds)->filter()->unique()->values()->all() : [$branchIds];
        $branches = Branch::whereKey($ids)->get();
        if (($historic = $branches->reject(fn (Branch $b) => $b->active))->isNotEmpty()) {
            throw ValidationException::withMessages([
                $field => $historic->map->displayShortName()->implode(', ').' es una unidad inactiva (histórica): solo se consulta.',
            ]);
        }
        $off = $branches->reject(fn (Branch $b) => $b->hasModule($module));
        if ($off->isNotEmpty()) {
            throw ValidationException::withMessages([
                $field => $off->map->displayShortName()->implode(', ').' no tiene encendido el módulo «'.$module->label().'».',
            ]);
        }
    }
}
