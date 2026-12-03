<?php

namespace App\Policies;

use App\Models\PatientMerge;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Unificar y revertir expedientes: Recepción, Administrativo y Admin (Gate `unificar-pacientes`).
 * Las reglas de negocio (no consigo mismo, no con un alias, revertir en orden) viven en
 * PatientMergeService y responden 422, no 403.
 */
class PatientMergePolicy
{
    public function create(User $user): bool
    {
        return Gate::forUser($user)->allows('unificar-pacientes');
    }

    public function revert(User $user, PatientMerge $merge): bool
    {
        return Gate::forUser($user)->allows('unificar-pacientes');
    }
}
