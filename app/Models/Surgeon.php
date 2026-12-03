<?php

namespace App\Models;

use App\Models\Concerns\IsSurgicalStaff;
use Illuminate\Database\Eloquent\Model;

/** Catálogo de cirujanos (personal quirúrgico). */
class Surgeon extends Model
{
    use IsSurgicalStaff;
}
