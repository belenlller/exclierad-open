<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Consentimiento que el paciente dio (en Exclie / Bóveda, o en la recepción del centro) para que un
 * cliente del nodo lea sus datos. En modo estricto es la única forma de pasar X-Exclie-Consent.
 */
class FhirConsent extends Model
{
    protected $fillable = ['patient_id', 'fhir_client_id', 'consent_ref', 'source', 'granted_at', 'expires_at', 'revoked_at'];

    protected $casts = [
        'granted_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function scopeVigente(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** ¿Hay un consentimiento vigente con ese id, de ese paciente y para ese cliente (o para todos)? */
    public static function grants(string $consentRef, int $patientId, int $clientId): bool
    {
        return self::vigente()
            ->where('consent_ref', $consentRef)
            ->where('patient_id', $patientId)
            ->where(fn ($q) => $q->whereNull('fhir_client_id')->orWhere('fhir_client_id', $clientId))
            ->exists();
    }
}
