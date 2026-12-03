<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Bitácora del nodo FHIR (append-only): cliente, recurso, paciente, consentimiento o puerta de
 * emergencia (motivo y actor), IP, estado HTTP y hora. Nunca se edita ni se borra.
 */
class FhirAuditEntry extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'fhir_audit_log';

    protected $fillable = [
        'fhir_client_id', 'client_name', 'operation', 'resource', 'patient_id', 'consent_ref',
        'break_glass', 'break_glass_reason', 'actor', 'status', 'ip_address', 'detail',
    ];

    protected $casts = [
        'break_glass' => 'boolean',
        'detail' => 'array',
        'status' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('La bitácora del nodo FHIR es append-only.'));
        static::deleting(fn () => throw new \LogicException('La bitácora del nodo FHIR es append-only.'));
    }
}
