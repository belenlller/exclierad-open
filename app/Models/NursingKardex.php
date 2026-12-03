<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Kárdex de Enfermería (encabezado por estudio). Hoja de administración de medicamentos. */
class NursingKardex extends Model
{
    protected $table = 'nursing_kardexes';

    protected $fillable = ['study_id', 'patient_id', 'diet', 'formula', 'notes', 'updated_by'];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function meds(): HasMany
    {
        return $this->hasMany(NursingKardexMed::class)->orderByDesc('created_at');
    }
}
