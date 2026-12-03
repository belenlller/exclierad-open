<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatientUserChannel extends Model
{
    protected $fillable = ['patient_user_id', 'type', 'value', 'verified_at', 'is_primary'];
    protected $casts = ['verified_at' => 'datetime', 'is_primary' => 'boolean'];

    public function patientUser(): BelongsTo
    {
        return $this->belongsTo(PatientUser::class);
    }
}
