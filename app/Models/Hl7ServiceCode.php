<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Equivalencia entre el código de servicio de otro sistema (OBR-4) y un tipo de estudio del catálogo. */
class Hl7ServiceCode extends Model
{
    protected $fillable = ['endpoint_id', 'code', 'coding_system', 'study_type_id'];

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }

    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(Hl7Endpoint::class, 'endpoint_id');
    }
}
