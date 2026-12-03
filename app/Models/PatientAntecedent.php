<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Antecedente del paciente (heredofamiliar, patológico, no patológico,
 * quirúrgico, ginecoobstétrico) — expediente clínico NOM-004.
 */
class PatientAntecedent extends Model
{
    public const TYPES = [
        'heredofamiliar' => 'Heredofamiliares',
        'patologico' => 'Personales patológicos',
        'no_patologico' => 'Personales no patológicos',
        'quirurgico' => 'Quirúrgicos',
        'ginecoobstetrico' => 'Ginecoobstétricos',
    ];

    protected $fillable = ['patient_id', 'type', 'description'];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}
