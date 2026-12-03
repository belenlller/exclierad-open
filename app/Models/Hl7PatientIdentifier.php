<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Número de expediente que otro sistema le asigna al paciente (PID-3), por autoridad asignadora. */
class Hl7PatientIdentifier extends Model
{
    protected $fillable = ['patient_id', 'authority', 'value', 'type', 'endpoint_id'];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}
