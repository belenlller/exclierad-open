<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\Study;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * ¿Por qué vía ve el paciente este estudio?
 *  - 'token': sesión de enlace (QR/correo/WhatsApp/ficha) tras el 2º factor; SOLO el estudio del token;
 *  - 'account': cuenta del paciente (guard `patient`); los estudios de sus expedientes ligados;
 *  - null: ninguna (el staff tiene sus propias rutas y su Policy).
 */
class PatientResultAccess
{
    public static function via(Study $study): ?string
    {
        // Una unidad sin portal de resultados no los muestra a pacientes (ni por enlace ni por cuenta).
        if (! $study->portalEnabled()) {
            return null;
        }
        if (ResultPortalSession::allows($study)) {
            return 'token';
        }

        $account = Auth::guard('patient')->user();
        if ($account && in_array(Patient::currentIdFor((int) $study->patient_id), $account->accessiblePatientIds(), true)) {
            return 'account';
        }

        return null;
    }

    /** Bitácora de un acceso del paciente a su resultado (append-only, sin el token en claro). */
    public static function audit(Request $request, string $action, Study $study, ?string $via, array $extra = []): void
    {
        $context = ['via' => $via];
        if ($via === 'token') {
            $context['token_id'] = session('portal_token_id');
        } elseif ($via === 'account') {
            $context['patient_user_id'] = Auth::guard('patient')->id();
        }

        AuditLog::create([
            'user_id' => Auth::guard('web')->id(),
            'action' => $action,
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'new_values' => array_filter([...$context, ...$extra], fn ($v) => $v !== null),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
