<?php

namespace App\Domain\Matriz2;

use App\Enums\StudyStatus;
use App\Enums\TestState;
use App\Enums\UserRole;
use App\Models\Study;
use App\Models\User;
use App\Models\UserListPreference;
use Illuminate\Support\Carbon;

/**
 * Índice de productividad del usuario (matriz 2, renglón 46): cuántos estudios de hoy hay en cada estado de la
 * prueba (citados, registrados o admitidos, iniciados, finalizados, dictados, aprobados), en barras. Cada
 * quien elige qué estados ve y si cuenta lo suyo o lo de su unidad; si no ha elegido, manda su tipo de usuario.
 */
final class ProductivityIndex
{
    public const PREF_KEY = 'productividad';

    /** Estados que puede contar el índice, en orden del flujo. */
    public const STATES = ['citado', 'admitido', 'comenzado', 'finalizado', 'dictado', 'aprobado'];

    /** @return array{states: list<string>, scope: string} */
    public static function defaultsFor(?UserRole $role): array
    {
        return match ($role) {
            UserRole::RECEPCION, UserRole::CAPTURISTA => ['states' => ['citado', 'admitido', 'comenzado'], 'scope' => 'unit'],
            UserRole::TECNICO => ['states' => ['citado', 'admitido', 'comenzado', 'finalizado'], 'scope' => 'mine'],
            UserRole::MEDICO, UserRole::DOCTOR_EXTERNO, UserRole::RADIOLOGO_MAESTRO, UserRole::RADIOLOGO_RESIDENTE => ['states' => ['finalizado', 'dictado', 'aprobado'], 'scope' => 'mine'],
            default => ['states' => self::STATES, 'scope' => 'unit'],
        };
    }

    /** @return array{states: list<string>, scope: string} */
    public static function configFor(User $user): array
    {
        $saved = UserListPreference::where('user_id', $user->id)->where('list_key', self::PREF_KEY)->value('columns');

        return is_array($saved) && isset($saved['states'], $saved['scope']) ? $saved : self::defaultsFor($user->role);
    }

    /** @return array{serie: list<array{name: string, count: int, state: string}>, config: array, options: list<array{value: string, label: string}>} */
    public static function compute(User $user, ?int $branchId): array
    {
        $config = self::configFor($user);
        $today = Carbon::today();
        $base = Study::query()->where('status', '!=', StudyStatus::CANCELADO->value)
            ->whereBetween('study_date', [$today, $today->copy()->endOfDay()])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId));
        if ($config['scope'] === 'mine') {
            $base->where(fn ($q) => $q->where('technician_id', $user->id)->orWhere('radiologist_id', $user->id));
        }

        $serie = [];
        foreach (self::STATES as $value) {
            if (! in_array($value, $config['states'], true)) {
                continue;
            }
            $state = TestState::from($value);
            $serie[] = ['name' => $state->label(), 'count' => TestState::constrain((clone $base), $state)->count(), 'state' => $value];
        }

        return [
            'serie' => $serie,
            'config' => $config,
            'options' => array_map(fn ($v) => ['value' => $v, 'label' => TestState::from($v)->label()], self::STATES),
        ];
    }
}
