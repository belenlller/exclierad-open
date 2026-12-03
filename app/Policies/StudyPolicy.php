<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Study;
use App\Models\User;
use App\Support\AccountScope;

/**
 * Autorización a nivel de objeto para estudios (M-001 / H-004).
 *
 * Matriz (skill policy-laravel §1): Admin/Administrativo ven todo; los perfiles
 * operativos (recepción, capturista, técnico, dependencia) quedan ligados a su
 * sucursal (`users.branch_id`). Los médicos (radiólogo/externo) NO se restringen
 * por sucursal: interpretan estudios de cualquier sede (pendiente confirmar con
 * el responsable del producto si debe acotarse, meta M-001).
 */
class StudyPolicy
{
    public function view(User $user, Study $study): bool
    {
        if (in_array($user->role, [UserRole::ADMIN, UserRole::ADMINISTRATIVO], true)) {
            return true;
        }

        // Los radiólogos (y los docentes del Hospital Escuela, que practican sobre todos) interpretan
        // estudios de cualquier sede.
        if (in_array($user->role, [UserRole::MEDICO, UserRole::DOCTOR_EXTERNO, ...UserRole::docentes()], true)) {
            return true;
        }

        if (in_array($user->role, [UserRole::RECEPCION, UserRole::CAPTURISTA, UserRole::TECNICO], true)) {
            // Acceso temporal vigente a un estudio de otra sede (matriz 2, renglón 15).
            return $this->sameBranch($user, $study) || \App\Models\StudyAccessGrant::allows($user, $study);
        }

        // Dependencia (MF-04): su unidad y, además, solo los estudios de SU convenio.
        if ($user->role === UserRole::DEPENDENCIA) {
            return $this->sameBranch($user, $study) && AccountScope::allows($user, $study);
        }

        // Médico referente (DOCTOR, MF-03): los estudios que él envió, de cualquier sede.
        if ($user->role === UserRole::DOCTOR) {
            // O un estudio que no envió, con acceso temporal vigente (matriz 2, renglón 15).
            return AccountScope::allows($user, $study) || \App\Models\StudyAccessGrant::allows($user, $study);
        }

        // Cualquier otro perfil: sin acceso directo, salvo acceso temporal vigente (matriz 2, renglón 15).
        return \App\Models\StudyAccessGrant::allows($user, $study);
    }

    /**
     * Escribir en el estudio (adquisición, códigos de procedimiento, objetos al PACS): la regla de view() SIN el
     * acceso temporal. Ese acceso «solo agrega visibilidad, nunca edición» (matriz 2, renglón 15); antes las
     * escrituras pedían view() y el acceso de solo ver dejaba reescribir la adquisición de un estudio de otra sede.
     */
    public function update(User $user, Study $study): bool
    {
        return match (true) {
            in_array($user->role, [UserRole::ADMIN, UserRole::ADMINISTRATIVO], true) => true,
            in_array($user->role, [UserRole::MEDICO, UserRole::DOCTOR_EXTERNO, ...UserRole::docentes()], true) => true,
            in_array($user->role, [UserRole::RECEPCION, UserRole::CAPTURISTA, UserRole::TECNICO], true) => $this->sameBranch($user, $study),
            $user->role === UserRole::DEPENDENCIA => $this->sameBranch($user, $study) && AccountScope::allows($user, $study),
            $user->role === UserRole::DOCTOR => AccountScope::allows($user, $study),
            default => false,
        };
    }

    /**
     * Descargar/entregar el PDF de resultados de un estudio (staff).
     * Misma regla que view(): el resultado es la parte más sensible del estudio.
     */
    public function viewResults(User $user, Study $study): bool
    {
        return $this->view($user, $study);
    }

    /** Sin sucursal asignada NO se accede a datos clínicos de sucursal ajena. */
    private function sameBranch(User $user, Study $study): bool
    {
        if ($study->branch_id === null) {
            return true;
        }

        return $user->branch_id !== null && (int) $user->branch_id === (int) $study->branch_id;
    }
}
