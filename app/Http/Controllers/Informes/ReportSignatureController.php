<?php

namespace App\Http\Controllers\Informes;

use App\Domain\Informes\SigningProfile;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Interpretation;
use App\Models\InterpretationSignature;
use App\Models\StudyType;
use App\Support\Informes\StudyScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Triple firma del informe (matriz 2, renglón 60): firmas de elaboración y de revisión de una versión,
 * y cuántas firmas pide cada servicio. Las reglas viven en SigningProfile; la aprobación (última
 * firma) sigue en InterpretationController::approve, que consulta SigningProfile::approvalBlocker.
 */
class ReportSignatureController extends Controller
{
    /** Estado de las firmas de esta versión y qué puede firmar quien pregunta (solo pantalla; la regla vive en el servidor). */
    public function show(Request $request, Interpretation $interpretation)
    {
        $user = $request->user();
        abort_unless($interpretation->study && StudyScope::allows($user, $interpretation->study), 404);
        $this->authorize('view', $interpretation);
        $interpretation->loadMissing(['studyType', 'practiceSource.user']);
        $state = SigningProfile::state($interpretation);
        $state['can'] = [
            'elaboracion' => $state['required'] >= 2 && SigningProfile::signBlocker($user, $interpretation, SigningProfile::LEVEL_ELABORATION) === null,
            'revision' => $state['required'] >= 3 && $user->can('aprobar-interpretacion')
                && SigningProfile::signBlocker($user, $interpretation, SigningProfile::LEVEL_REVIEW) === null,
        ];
        $state['approval_blocker'] = $user->can('aprobar-interpretacion') ? SigningProfile::approvalBlocker($user, $interpretation) : null;

        return response()->json($state);
    }

    public function store(Request $request, Interpretation $interpretation, string $level)
    {
        abort_unless(in_array($level, [SigningProfile::LEVEL_ELABORATION, SigningProfile::LEVEL_REVIEW], true), 404);
        $user = $request->user();
        abort_unless($interpretation->study && StudyScope::allows($user, $interpretation->study), 404);
        $request->validate(['signature_ack' => 'accepted'], ['signature_ack.accepted' => 'Confirma que firmas esta versión del informe.']);

        $result = DB::transaction(function () use ($interpretation, $level, $user, $request) {
            // Bloqueo para que dos firmas simultáneas del mismo nivel no pasen las dos.
            $fresh = Interpretation::with(['studyType', 'practiceSource'])->lockForUpdate()->findOrFail($interpretation->id);
            if ($blocker = SigningProfile::signBlocker($user, $fresh, $level)) {
                return $blocker;
            }
            $hash = SigningProfile::contentHash($fresh);
            $signature = InterpretationSignature::create([
                'interpretation_id' => $fresh->id, 'user_id' => $user->id, 'level' => $level,
                'content_sha256' => $hash, 'signed_at' => now(),
            ]);
            AuditLog::create([
                'user_id' => $user->id,
                'action' => $level === SigningProfile::LEVEL_ELABORATION ? 'INTERPRETATION_SIGNED_ELABORATION' : 'INTERPRETATION_SIGNED_REVIEW',
                'description' => 'Firma de '.($level === SigningProfile::LEVEL_ELABORATION ? 'elaboración' : 'revisión')
                    ." del informe de {$fresh->studyType?->name}, versión {$fresh->version}.",
                'patient_id' => $fresh->study->patient_id, 'study_id' => $fresh->study_id,
                'model_type' => Interpretation::class, 'model_id' => $fresh->id,
                'new_values' => ['level' => $level, 'content_sha256' => $hash, 'signature_id' => $signature->id],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);

            return null;
        });

        if ($result !== null) {
            return $request->expectsJson() ? response()->json(['message' => $result], 403) : back()->with('error', $result);
        }

        return $request->expectsJson()
            ? response()->json(SigningProfile::state($interpretation->fresh(['studyType', 'practiceSource.user'])), 201)
            : back()->with('success', 'Firma registrada.');
    }

    /** Cuántas firmas pide el informe de un servicio. Lo decide quien gestiona catálogos. */
    public function configure(Request $request)
    {
        $data = $request->validate([
            'study_type_id' => 'required|integer|exists:study_types,id',
            'levels' => ['required', 'integer', Rule::in([1, 2, 3])],
        ]);
        $type = StudyType::findOrFail($data['study_type_id']);
        $before = $type->report_signature_levels;
        $type->forceFill(['report_signature_levels' => $data['levels'] === 1 ? null : $data['levels']])->save();
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => 'REPORT_SIGNATURE_LEVELS_CONFIG',
            'description' => "Firmas del informe de «{$type->name}»: ".SigningProfile::LEVEL_LABELS[$data['levels']],
            'model_type' => StudyType::class, 'model_id' => $type->id,
            'old_values' => ['levels' => $before], 'new_values' => ['levels' => $data['levels']],
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Configuración guardada.');
    }
}
