<?php

namespace App\Events;

use App\Models\Study;
use Illuminate\Foundation\Events\Dispatchable;

/** La adquisición terminó (técnico o MPPS COMPLETED). */
class StudyExamCompleted
{
    use Dispatchable;

    public function __construct(public Study $study, public string $source = 'ris') {}
}
