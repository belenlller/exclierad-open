<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Código de procedimiento registrado en un estudio (matriz 2, renglón 59). */
class StudyProcedureCode extends Model
{
    protected $fillable = ['study_id', 'system', 'code', 'description', 'created_by'];
}
