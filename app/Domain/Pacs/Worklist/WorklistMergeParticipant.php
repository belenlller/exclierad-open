<?php

namespace App\Domain\Pacs\Worklist;

use App\Domain\Patients\Contracts\PatientMergeParticipant;
use App\Models\Patient;
use App\Models\PatientMerge;
use Illuminate\Support\Facades\DB;

/**
 * Unificación de expedientes e IHE PIR: PatientMergeService mueve los estudios del alias al expediente
 * final con una actualización directa (sin eventos del modelo), así que aquí se pide reescribir la
 * worklist pendiente de los dos expedientes en cuanto la unificación (o su reversa) se confirma. La
 * modalidad que vuelva a consultar ya recibe el PatientID y el nombre del expediente vigente.
 * No mueve registros propios: no anota nada en la unificación.
 */
class WorklistMergeParticipant implements PatientMergeParticipant
{
    public function __construct(private readonly WorklistPublisher $publisher) {}

    public function preview(Patient $source, Patient $target): array
    {
        return [];
    }

    public function merge(PatientMerge $merge, Patient $source, Patient $target): void
    {
        $this->resyncAfterCommit([(int) $source->id, (int) $target->id]);
    }

    public function revert(PatientMerge $merge): void
    {
        $this->resyncAfterCommit([(int) $merge->source_patient_id, (int) $merge->target_patient_id]);
    }

    /** @param  list<int>  $patientIds */
    private function resyncAfterCommit(array $patientIds): void
    {
        if (! $this->publisher->enabled()) {
            return;
        }
        DB::afterCommit(function () use ($patientIds) {
            foreach ($patientIds as $id) {
                $this->publisher->syncPatient($id);
            }
        });
    }
}
