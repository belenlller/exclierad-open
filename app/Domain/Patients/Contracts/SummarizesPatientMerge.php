<?php

namespace App\Domain\Patients\Contracts;

use App\Models\Patient;
use App\Models\PatientMerge;

/**
 * Opcional para un PatientMergeParticipant: qué aportó a una unificación YA hecha, para el resumen
 * que se guarda en patient_merges.summary (pestaña "Unificaciones" del Expediente y bitácora).
 *
 * Si un participante no lo implementa, el resumen usa su preview() tomado justo antes de que mueva
 * nada (lo mismo que mostró la ventana de unificar). Implementarlo sirve cuando lo real puede diferir
 * de lo previsto (p. ej. los puntos que de verdad pasaron).
 */
interface SummarizesPatientMerge
{
    /**
     * Se llama dentro de la transacción, después de merge().
     *
     * @return array<int, array{table: string, label: string, count: int}>
     */
    public function summary(PatientMerge $merge, Patient $source, Patient $target): array;
}
