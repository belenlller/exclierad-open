<?php

namespace App\Models;

use App\Models\Concerns\IsSurgicalStaff;
use Illuminate\Database\Eloquent\Model;

/** Catálogo de anestesiólogos (personal quirúrgico). */
class Anesthesiologist extends Model
{
    use IsSurgicalStaff;
}
