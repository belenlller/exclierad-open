<?php

namespace App\Domain\Matriz2;

use App\Models\Hl7PatientIdentifier;
use App\Models\Patient;
use App\Models\PatientMerge;
use Illuminate\Database\Eloquent\Builder;

/**
 * Búsqueda por números en la lista de trabajo (matriz 2, renglones 13 y 41).
 *
 *  - Uno o varios números de paciente (expediente o identificador de otro sistema por HL7), separados por
 *    espacio, coma o punto y coma: «1024, 2048» trae los estudios de los dos. «EXP-1024» también vale.
 *  - «EST-55»: el estudio (cita) con ese folio; es lo que imprime el código de barras de la etiqueta.
 * Un expediente unificado trae también los estudios de sus alias, y un alias lleva al vigente.
 * Si el texto no es de números, devuelve null y la lista busca por nombre como siempre.
 */
final class StudySearchTerms
{
    /** @return array{patients: list<int>, studies: list<int>}|null */
    public static function parse(?string $search): ?array
    {
        $tokens = preg_split('/[\s,;]+/', trim((string) $search), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($tokens === []) {
            return null;
        }
        $patients = [];
        $studies = [];
        foreach ($tokens as $token) {
            if (preg_match('/^(?:EST|E)-?(\d{1,10})$/i', $token, $m)) {
                $studies[] = (int) $m[1];
            } elseif (preg_match('/^(?:EXP-?|#)?(\d{1,10})$/i', $token, $m)) {
                $patients[] = (int) $m[1];
            } else {
                return null;
            }
        }

        return ['patients' => self::expandPatients($patients, $tokens), 'studies' => array_values(array_unique($studies))];
    }

    /** Restringe la consulta de estudios a esos números. */
    public static function apply(Builder $query, array $terms): Builder
    {
        return $query->where(function ($q) use ($terms) {
            $q->whereIn('patient_id', $terms['patients'] ?: [0]);
            if ($terms['studies'] !== []) {
                $q->orWhereIn('id', $terms['studies']);
            }
        });
    }

    /**
     * Números de expediente más los identificadores de otros sistemas (HL7 PID-3) y las unificaciones: el
     * vigente de un alias y los alias de un vigente.
     *
     * @param  list<int>  $numbers
     * @param  list<string>  $tokens
     * @return list<int>
     */
    private static function expandPatients(array $numbers, array $tokens): array
    {
        if ($numbers === []) {
            return [];
        }
        $ids = collect($numbers)->map(fn (int $n) => Patient::currentIdFor($n))->merge($numbers);
        $raw = array_map(fn ($t) => preg_replace('/^(?:EXP-?|#)/i', '', $t), $tokens);
        $ids = $ids->merge(Hl7PatientIdentifier::whereIn('value', $raw)->pluck('patient_id'));
        $ids = $ids->merge(PatientMerge::whereIn('target_patient_id', $ids->all())->where('is_active', true)->pluck('source_patient_id'));

        return $ids->map(fn ($id) => (int) $id)->unique()->values()->all();
    }
}
