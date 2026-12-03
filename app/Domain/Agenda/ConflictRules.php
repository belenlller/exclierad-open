<?php

namespace App\Domain\Agenda;

use App\Enums\StudyStatus;
use App\Models\Patient;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\TestConflictRule;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Reglas de conflicto entre pruebas al agendar (matriz 2, renglón 52). Se revisan contra las otras citas del
 * mismo paciente que no están canceladas (las nuevas de la misma alta también cuentan).
 *
 *  - exclusion (A, B, N h): el paciente no puede tener A y B a menos de N horas una de otra (24 h si no se dice).
 *  - min_interval (A, B, N h): entre A y B tiene que haber al menos N horas, en cualquier orden.
 *  - max_interval (A, B, N h): B solo se agenda si hay una A en las N horas anteriores.
 *  - patient (A): A solo para el sexo indicado y dentro del rango de edad.
 *
 * Devuelve los mensajes de las reglas que se rompen; vacío si ninguna.
 */
class ConflictRules
{
    /**
     * @param  list<int>  $studyTypeIds  pruebas de la cita que se agenda
     * @param  list<array{start: CarbonInterface, study_type_ids: list<int>}>  $siblings  otras citas de la misma alta
     * @return list<string>
     */
    public function check(int $patientId, array $studyTypeIds, CarbonInterface $start, ?int $ignoreStudyId = null, array $siblings = []): array
    {
        $studyTypeIds = array_values(array_unique(array_map('intval', $studyTypeIds)));
        if ($studyTypeIds === []) {
            return [];
        }
        $rules = TestConflictRule::where('active', true)
            ->where(fn ($q) => $q->whereIn('study_type_id', $studyTypeIds)->orWhereIn('other_study_type_id', $studyTypeIds))
            ->get();
        if ($rules->isEmpty()) {
            return [];
        }

        $patient = Patient::find($patientId);
        $others = $this->otherAppointments($patientId, $ignoreStudyId)->concat(collect($siblings)->map(fn ($s) => [
            'start' => $s['start'], 'types' => array_map('intval', $s['study_type_ids']),
        ]));
        $names = StudyType::whereIn('id', $rules->pluck('study_type_id')->merge($rules->pluck('other_study_type_id'))->filter())->pluck('name', 'id');

        $errors = [];
        foreach ($rules as $rule) {
            $a = (int) $rule->study_type_id;
            $b = (int) $rule->other_study_type_id;
            $hours = (int) ($rule->hours ?? 24);
            $label = fn (string $default) => $rule->message ?: $default;

            switch ($rule->type) {
                case 'patient':
                    if (in_array($a, $studyTypeIds, true) && $patient && ! $this->patientAllowed($rule, $patient)) {
                        $errors[] = $label("{$names[$a]} no se agenda a este paciente (regla por sexo o edad).");
                    }
                    break;
                case 'exclusion':
                case 'min_interval':
                    foreach ([[$a, $b], [$b, $a]] as [$mine, $theirs]) {
                        if (! in_array($mine, $studyTypeIds, true)) {
                            continue;
                        }
                        $hit = $others->first(fn ($o) => in_array($theirs, $o['types'], true)
                            && abs($o['start']->diffInMinutes($start, false)) < $hours * 60);
                        if ($hit) {
                            $errors[] = $label(($rule->type === 'exclusion' ? 'Exclusión' : 'Intervalo mínimo').": {$names[$mine]} y {$names[$theirs]}"
                                ." necesitan al menos {$hours} h de separación (hay una cita el ".$hit['start']->format('d-m-Y H:i').').');
                            break;
                        }
                    }
                    break;
                case 'max_interval':
                    if (in_array($b, $studyTypeIds, true)) {
                        $ok = $others->contains(fn ($o) => in_array($a, $o['types'], true)
                            && $o['start'] <= $start && $o['start']->diffInMinutes($start) <= $hours * 60);
                        if (! $ok) {
                            $errors[] = $label("Intervalo máximo: {$names[$b]} va dentro de las {$hours} h siguientes a {$names[$a]}, y no hay esa cita.");
                        }
                    }
                    break;
            }
        }

        return array_values(array_unique($errors));
    }

    /** @return Collection<int, array{start: CarbonInterface, types: list<int>}> */
    private function otherAppointments(int $patientId, ?int $ignoreStudyId): Collection
    {
        return Study::with('studyTypes:id')->where('patient_id', $patientId)
            ->where('status', '!=', StudyStatus::CANCELADO->value)
            ->whereNull('deferred_at')
            ->when($ignoreStudyId, fn ($q) => $q->whereKeyNot($ignoreStudyId))
            ->whereNotNull('study_date')
            ->get(['id', 'study_date'])
            ->map(fn (Study $s) => ['start' => $s->study_date, 'types' => $s->studyTypes->pluck('id')->map(fn ($id) => (int) $id)->all()]);
    }

    private function patientAllowed(TestConflictRule $rule, Patient $patient): bool
    {
        if ($rule->allowed_gender !== null) {
            $g = strtoupper(mb_substr((string) $patient->gender, 0, 1));
            if ($g !== $rule->allowed_gender) {
                return false;
            }
        }
        $age = $patient->age;
        if ($rule->min_age !== null && ($age === null || $age < $rule->min_age)) {
            return false;
        }

        return ! ($rule->max_age !== null && ($age === null || $age > $rule->max_age));
    }
}
