<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Vínculo cuenta ↔ expediente. relationship: self | representative | tutor.
 * consent_at = consentimiento registrado; revoked_at = acceso revocado (transición a los 18).
 */
class PatientUserLink extends Model
{
    protected $fillable = [
        'patient_user_id', 'patient_id', 'relationship',
        'consent_at', 'revoked_at', 'created_by_user_id',
    ];
    protected $casts = ['consent_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function patientUser(): BelongsTo
    {
        return $this->belongsTo(PatientUser::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function isActive(): bool
    {
        return $this->consent_at !== null && $this->revoked_at === null;
    }
}
