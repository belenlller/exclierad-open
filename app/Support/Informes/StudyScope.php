<?php

namespace App\Support\Informes;

use App\Enums\UserRole;
use App\Models\Interpretation;
use App\Models\Study;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Alcance de las pantallas de informes: las mismas reglas que la bandeja de Procedimientos
 * (InterpretationController::index): unidad, cuentas externas y «solo mis asignados» del radiólogo.
 * Un estudio suelto se autoriza con StudyPolicy::view; los borradores, con InterpretationPolicy::view.
 */
class StudyScope
{
    public static function apply(Builder $studies, User $user, mixed $requestedBranch = null): Builder
    {
        $branchId = \App\Support\AccountScope::ignoresBranch($user) ? null : $user->scopedBranch($requestedBranch);
        if ($branchId) {
            $studies->where('studies.branch_id', $branchId);
        }
        \App\Support\AccountScope::apply($studies, $user);

        $radiologistRoles = [UserRole::MEDICO, UserRole::DOCTOR_EXTERNO, UserRole::RADIOLOGO_MAESTRO, UserRole::RADIOLOGO_RESIDENTE];
        if (in_array($user->role, $radiologistRoles, true) && ! $user->seesAllStudies()) {
            $studies->where('studies.radiologist_id', $user->id);
        }

        return $studies;
    }

    /** ¿Puede ver este estudio en las pantallas de informes? */
    public static function allows(User $user, Study $study): bool
    {
        return $user->can('view', $study) && self::apply(Study::whereKey($study->id), $user)->exists();
    }

    /** Quita lo que el usuario no puede leer (borradores para quien solo consulta). */
    public static function visibleInterpretations(User $user, Collection $interpretations): Collection
    {
        return $interpretations->filter(fn (Interpretation $i) => $user->can('view', $i))->values();
    }
}
