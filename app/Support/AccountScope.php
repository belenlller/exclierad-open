<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Models\Study;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Alcance de las cuentas EXTERNAS:
 *  - Dependencia (MF-04): solo los estudios de SU convenio (`users.payer_id` = `studies.payer_id`).
 *  - Médico referente, rol DOCTOR (MF-03): solo los estudios que él envió (`users.doctor_id` =
 *    `studies.doctor_id`), de cualquier sede.
 * Sin convenio o ficha asignados no ven ninguno. Es la regla única que usan la bandeja de
 * Procedimientos, la búsqueda de pacientes, el PDF (StudyPolicy) y el tablero.
 */
final class AccountScope
{
    /** ¿La cuenta está acotada a sus propios estudios? */
    public static function restricted(?User $user): bool
    {
        return $user !== null && in_array($user->role, self::roles(), true);
    }

    /** @return list<UserRole> */
    public static function roles(): array
    {
        return [UserRole::DEPENDENCIA, UserRole::DOCTOR];
    }

    /** El médico referente ve lo que refirió en cualquier sede: su alcance no es la unidad. */
    public static function ignoresBranch(?User $user): bool
    {
        return $user?->role === UserRole::DOCTOR;
    }

    /** Acota una consulta de estudios (tabla `studies`) a lo que la cuenta puede ver. */
    public static function apply(Builder $query, User $user): Builder
    {
        if (! self::restricted($user)) {
            return $query;
        }
        $table = $query->getModel()->getTable();

        return match ($user->role) {
            UserRole::DEPENDENCIA => $user->payer_id
                ? $query->where("{$table}.payer_id", $user->payer_id)
                : $query->whereRaw('1 = 0'),
            UserRole::DOCTOR => $user->doctor_id
                ? $query->where("{$table}.doctor_id", $user->doctor_id)
                : $query->whereRaw('1 = 0'),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /** ¿La cuenta puede ver este estudio? (Para las demás cuentas no decide: siempre true.) */
    public static function allows(User $user, Study $study): bool
    {
        if (! self::restricted($user)) {
            return true;
        }

        return match ($user->role) {
            UserRole::DEPENDENCIA => $user->payer_id !== null && (int) $study->payer_id === (int) $user->payer_id,
            UserRole::DOCTOR => $user->doctor_id !== null && (int) $study->doctor_id === (int) $user->doctor_id,
            default => false,
        };
    }
}
