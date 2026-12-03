<?php

namespace App\Models;

use App\Models\Concerns\IsSurgicalStaff;
use Illuminate\Database\Eloquent\Model;

/** Catálogo de enfermeras/os (personal quirúrgico: instrumentista / circulante). */
class Nurse extends Model
{
    use IsSurgicalStaff;
}
