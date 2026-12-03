<?php

namespace App\Domain\Fhir;

use App\Models\FhirConsent;
use App\Models\Patient;

/**
 * ¿Este cliente puede leer a este paciente, y con qué derecho?
 *  - `consent`: X-Exclie-Consent vigente. En modo demo (FHIR_CONSENT_MODE=demo) basta un id con prefijo
 *    «demo-» (SIMULADO, se documenta así en el demo); en modo estricto, solo los registrados en
 *    fhir_consents para ese paciente y ese cliente (o para todos los clientes).
 *  - `break_glass`: X-Exclie-Break-Glass con motivo, sin consentimiento válido. Alcance mínimo.
 *  - null: nada → el 404 uniforme. La CURP sin verificar también es null (no se distingue).
 */
final class ConsentGate
{
    public const CONSENT = 'consent';

    public const BREAK_GLASS = 'break_glass';

    public function decide(FhirContext $ctx, Patient $patient): ?string
    {
        if ($patient->curp_verified_at === null) {
            return null;
        }

        if ($ctx->consentRef !== null && $this->consentValid($ctx, $patient)) {
            return self::CONSENT;
        }

        return $ctx->breakGlassReason !== null ? self::BREAK_GLASS : null;
    }

    private function consentValid(FhirContext $ctx, Patient $patient): bool
    {
        if (config('fhir.consent_mode') === 'demo' && str_starts_with((string) $ctx->consentRef, 'demo-')) {
            return true;
        }

        return FhirConsent::grants((string) $ctx->consentRef, $patient->id, $ctx->client->id);
    }
}
