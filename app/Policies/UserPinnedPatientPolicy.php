<?php

namespace App\Policies;

use App\Models\User;
use App\Models\UserPinnedPatient;

/**
 * Autorización a nivel de objeto del pin de pacientes (M-006).
 *
 * Regla única: un pin solo lo ve/edita/borra su DUEÑO (`user_id`). Cierra el IDOR sobre el
 * pin — que un usuario desfije o reetiquete el seguimiento de otro pasando un id enumerable.
 * Complementa al Gate `fijar-pacientes` (quién PUEDE fijar) con el ownership (sobre QUÉ pin).
 */
class UserPinnedPatientPolicy
{
    public function view(User $user, UserPinnedPatient $pin): bool
    {
        return $user->id === $pin->user_id;
    }

    public function update(User $user, UserPinnedPatient $pin): bool
    {
        return $user->id === $pin->user_id;
    }

    public function delete(User $user, UserPinnedPatient $pin): bool
    {
        return $user->id === $pin->user_id;
    }
}
