<?php

namespace App\Http\Controllers\Informes;

use App\Http\Controllers\Controller;
use App\Models\Interpretation;
use App\Models\Study;
use App\Support\Informes\StudyScope;
use Illuminate\Http\Request;

/**
 * Reportes previos del paciente en la ventana de interpretación (cédula 123): se leen en un panel
 * sin cambiar el estudio que se está interpretando. Solo lo que el usuario puede ver.
 */
class PriorReportController extends Controller
{
    public function index(Request $request, Study $study)
    {
        $user = $request->user();
        abort_unless(StudyScope::allows($user, $study), 404);

        $studies = StudyScope::apply(Study::query(), $user)
            ->where('patient_id', $study->patient_id)
            ->whereKeyNot($study->id)
            ->with(['studyTypes:id,name,modality_id', 'studyTypes.modality:id,name,code',
                'interpretations' => fn ($q) => $q->where('kind', 'oficial')->where('is_current', true)
                    ->with(['studyType:id,name', 'approver:id,name', 'user:id,name'])])
            ->orderByDesc('study_date')->limit(50)->get();

        $rows = $studies->flatMap(function (Study $s) use ($user) {
            return StudyScope::visibleInterpretations($user, $s->interpretations)->map(function (Interpretation $i) use ($s) {
                $i->prepareForScreen();

                return [
                    'id' => $i->id,
                    'study_id' => $s->id,
                    'study_date' => $s->study_date?->toDateString(),
                    'service' => $i->studyType?->name,
                    'modality' => $s->studyTypes->firstWhere('id', $i->study_type_id)?->modality?->code,
                    'approved' => (int) $i->status === 11,
                    'version' => $i->version,
                    'author' => $i->approver?->name ?? $i->user?->name,
                    'tecnica' => $i->tecnica,
                    'text' => $i->text_plain ?? $i->text,
                    'impresion' => $i->impresion,
                    'diagnoses' => $i->diagnoses,
                ];
            });
        })->values();

        return response()->json(['reports' => $rows]);
    }
}
