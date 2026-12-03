<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Código de procedimiento del catálogo cargado por la institución (matriz 2, renglón 59). */
class ProcedureCode extends Model
{
    public const SYSTEMS = ['CIE9MC' => 'CIE-9-MC (procedimientos)', 'CIE10PCS' => 'CIE-10 (procedimientos)'];

    protected $fillable = ['system', 'code', 'description'];
}
