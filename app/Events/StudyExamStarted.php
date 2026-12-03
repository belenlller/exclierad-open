<?php

namespace App\Events;

use App\Models\Study;
use Illuminate\Foundation\Events\Dispatchable;

/** El técnico (o la modalidad por MPPS) empezó la adquisición. */
class StudyExamStarted
{
    use Dispatchable;

    public function __construct(public Study $study, public string $source = 'ris') {}
}
