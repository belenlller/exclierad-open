<?php

namespace Tests\Feature\Concerns;

use App\Models\Patient;
use App\Models\ResultToken;
use App\Models\Study;

/**
 * Sesión del portal ya abierta por un enlace (como queda tras el 2º factor), acotada al estudio.
 * Para pruebas de otros módulos que solo necesitan "el paciente está viendo su resultado".
 */
trait OpensResultPortal
{
    protected function portalSessionFor(Study $study, ?ResultToken $token = null): array
    {
        $token ??= ResultToken::issueFor($study);

        return [
            'patient_auth_id' => Patient::currentIdFor((int) $study->patient_id),
            'portal_token_id' => $token->id,
            'portal_study_id' => $study->id,
            'portal_started_at' => now()->getTimestamp(),
        ];
    }
}
