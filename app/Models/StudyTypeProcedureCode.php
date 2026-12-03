<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Código de procedimiento por omisión de un tipo de estudio (matriz 2, renglón 59). */
class StudyTypeProcedureCode extends Model
{
    protected $fillable = ['study_type_id', 'system', 'code'];
}
