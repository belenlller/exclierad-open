<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Models\Study;
use App\Models\User;

/**
 * ¿El usuario puede ATENDER este estudio? La misma regla con la que la bandeja de Procedimientos
 * (InterpretationController::index) decide qué estudios le enseña, para que nadie actúe por id sobre
 * un estudio que no le aparece:
 *  - Admin: todos.
 *  - Cuentas externas (dependencia, médico referente): solo lo suyo (AccountScope).
 *  - El resto: solo su unidad, salvo «Ver todas las unidades» (el referente no se acota por unidad).
 *    Un estudio sin unidad no lo alcanza nadie casado a una (la bandeja tampoco se lo enseña).
 *  - Radiólogos sin «Ver todos los procedimientos» (en exclierad-2.0, por omisión el médico externo):
 *    solo los estudios donde son el radiólogo asignado.
 *
 * El permiso por ROL (qué puede hacer con el estudio) va aparte, en el Gate o la policy de cada acción.
 */
final class StudyAccess
{
    private const RADIOLOGISTS = [
        UserRole::MEDICO, UserRole::DOCTOR_EXTERNO, UserRole::RADIOLOGO_MAESTRO, UserRole::RADIOLOGO_RESIDENTE,
    ];

    public static function canAttend(User $user, Study $study): bool
    {
        if ($user->role === UserRole::ADMIN) {
            return true;
        }

        if (! AccountScope::allows($user, $study)) {
            return false;
        }

        if (! AccountScope::ignoresBranch($user) && ! $user->seesAllBranches()) {
            if ($user->branch_id === null || $study->branch_id === null
                || (int) $user->branch_id !== (int) $study->branch_id) {
                return false;
            }
        }

        if (in_array($user->role, self::RADIOLOGISTS, true) && ! $user->seesAllStudies()) {
            return (int) $study->radiologist_id === (int) $user->id;
        }

        return true;
    }
}
