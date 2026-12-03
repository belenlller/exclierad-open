<?php

namespace App\Http\Controllers\Informes;

use App\Domain\Informes\SigningProfile;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Interpretation;
use App\Support\Informes\StudyScope;
use Illuminate\Http\Request;

/**
 * Firma de nivel 1 (cédula 119 y 126): quien transcribe sin perfil de firma (el residente) firma su
 * transcripción y la deja por validar. No aprueba nada ni libera el informe: el nivel 2 es la firma del
 * maestro al aprobar la versión oficial que nace de esta transcripción.
 */
class TranscriptionSignatureController extends Controller
{
    public function store(Request $request, Interpretation $interpretation)
    {
        $user = $request->user();
        abort_unless($interpretation->study && StudyScope::allows($user, $interpretation->study), 404);
        abort_unless(SigningProfile::canSignTranscription($user, $interpretation), 403,
            'Solo quien transcribió sin perfil de firma firma su transcripción.');
        if ($interpretation->transcription_signed_at) {
            return back()->with('error', 'Esta transcripción ya está firmada y espera validación.');
        }
        if ($interpretation->reviewed_at) {
            return back()->with('error', 'Tu maestro ya revisó esta transcripción.');
        }

        $interpretation->update(['transcription_signed_at' => now()]);
        $hash = hash('sha256', implode("\u{1F}", [(string) $interpretation->tecnica, (string) $interpretation->text,
            (string) $interpretation->impresion, json_encode($interpretation->diagnoses)]));
        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'TRANSCRIPTION_SIGNED',
            'description' => "Transcripción firmada (nivel 1), versión {$interpretation->version}; queda por validar.",
            'patient_id' => $interpretation->study->patient_id,
            'study_id' => $interpretation->study_id,
            'model_type' => Interpretation::class,
            'model_id' => $interpretation->id,
            'new_values' => ['level' => 1, 'content_sha256' => $hash],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Transcripción firmada. Queda por validar: la firma tu maestro.');
    }
}
