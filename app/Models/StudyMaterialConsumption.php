<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Consumo real de un insumo en un estudio/procedimiento (descuenta stock). */
class StudyMaterialConsumption extends Model
{
    protected $fillable = ['study_id', 'material_id', 'quantity', 'recorded_by'];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }
}
