<?php

namespace App\Domain\Fhir;

use App\Models\AuditLog;
use App\Models\FhirAuditEntry;
use App\Models\FhirClient;
use Illuminate\Http\Request;

/**
 * Bitácora del nodo (contrato §Reglas): cliente, recurso, paciente, consentimiento o puerta de
 * emergencia, IP y hora. La puerta de emergencia queda además en `audit_log` (bitácora del expediente),
 * para que el centro la vea junto al resto de accesos del paciente y pueda avisarle después.
 */
final class FhirAudit
{
    public static function record(
        Request $request,
        string $operation,
        int $status,
        ?FhirContext $ctx = null,
        ?string $resource = null,
        ?int $patientId = null,
        ?string $access = null,
        array $detail = [],
        ?FhirClient $client = null,
    ): void {
        $client ??= $ctx?->client;
        $breakGlass = $access === ConsentGate::BREAK_GLASS;

        FhirAuditEntry::create([
            'fhir_client_id' => $client?->id,
            'client_name' => $client?->name,
            'operation' => mb_substr($operation, 0, 32),
            'resource' => $resource !== null ? mb_substr($resource, 0, 64) : null,
            'patient_id' => $patientId,
            'consent_ref' => $access === ConsentGate::CONSENT ? $ctx?->consentRef : null,
            'break_glass' => $breakGlass,
            'break_glass_reason' => $breakGlass ? $ctx?->breakGlassReason : null,
            'actor' => $ctx?->actor,
            'status' => $status,
            'ip_address' => $request->ip(),
            'detail' => $detail ?: null,
        ]);

        if ($breakGlass && $patientId !== null && $status < 400) {
            AuditLog::create([
                'user_id' => null,
                'action' => 'FHIR_BREAK_GLASS',
                'patient_id' => $patientId,
                'new_values' => [
                    'cliente' => $client?->name,
                    'recurso' => $resource,
                    'motivo' => $ctx?->breakGlassReason,
                    'actor' => $ctx?->actor,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            ]);
        }
    }
}
