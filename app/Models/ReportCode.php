<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Código de clasificación para el reporte que no es CIE: BI-RADS, ACR u otro catálogo del cliente. */
class ReportCode extends Model
{
    protected $fillable = ['system', 'code', 'description', 'source', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
