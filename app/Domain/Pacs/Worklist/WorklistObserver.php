<?php

namespace App\Domain\Pacs\Worklist;

use App\Models\Patient;
use App\Models\Study;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

/**
 * Lleva los cambios del RIS a la Modality Worklist cuando la transacción ya se confirmó: así el estudio
 * llega con sus servicios ya ligados (los controladores crean el estudio y luego le ligan los servicios
 * dentro de la misma transacción). Con la worklist apagada no hace nada.
 */
class WorklistObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(private readonly WorklistPublisher $publisher) {}

    /** Estudio: admisión, cambio de servicios, sala, fecha, paciente o estado. */
    public function saved(Study|Patient $model): void
    {
        if (! $this->publisher->enabled()) {
            return;
        }
        if ($model instanceof Study) {
            $this->publisher->syncStudy($model);

            return;
        }
        // Paciente corregido (IHE PIR): se reescribe su worklist pendiente con los datos nuevos.
        if ($model->wasChanged(['first_name', 'paternal_last_name', 'maternal_last_name', 'birth_date', 'gender'])) {
            $this->publisher->syncPatient((int) $model->id);
        }
    }
}
