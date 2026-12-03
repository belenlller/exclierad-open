<?php

namespace App\Events;

use App\Models\Study;
use Illuminate\Foundation\Events\Dispatchable;

/** El paciente llegó y el estudio quedó admitido (registro de recepción). La lista de trabajo de la modalidad (MWL) puede escucharlo. */
class StudyAdmitted
{
    use Dispatchable;

    public function __construct(public Study $study, public string $source = 'ris') {}
}
