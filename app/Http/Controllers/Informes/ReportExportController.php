<?php

namespace App\Http\Controllers\Informes;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Interpretation;
use App\Models\Study;
use App\Services\InterpretationDocxService;
use App\Services\InterpretationPdfService;
use Illuminate\Http\Request;

/**
 * El informe en Word (.docx) con el membrete de la sede (matriz 2, renglón 60). Mismas reglas que el
 * PDF (InterpretationController::showPdf y showStudyPdf): el borrador solo lo baja quien lo edita, y
 * el personal ligado a una sede, solo lo de su sede. Cada descarga queda en la bitácora.
 */
class ReportExportController extends Controller
{
    public function interpretation(Request $request, Interpretation $interpretation, InterpretationDocxService $docx, InterpretationPdfService $pdf)
    {
        $interpretation->loadMissing(['study.patient', 'studyType']);
        $this->authorize('view', $interpretation);
        $this->authorize('viewResults', $interpretation->study);

        // NOM-004: siempre la versión vigente del mismo servicio.
        $current = $interpretation->is_current ? $interpretation
            : (Interpretation::where('study_id', $interpretation->study_id)->where('study_type_id', $interpretation->study_type_id)
                ->where('is_current', true)->first() ?? $interpretation);
        $this->authorize('view', $current);

        return $this->download($request, $current->study, collect([$current]), $docx);
    }

    public function study(Request $request, Study $study, InterpretationDocxService $docx, InterpretationPdfService $pdf)
    {
        $this->authorize('viewResults', $study);
        $interpretations = $pdf->currentFor($study)->filter(fn (Interpretation $i) => $request->user()->can('view', $i))->values();
        abort_if($interpretations->isEmpty(), 404, 'El estudio no tiene reportes que pueda ver.');

        return $this->download($request, $study, $interpretations, $docx);
    }

    private function download(Request $request, Study $study, $interpretations, InterpretationDocxService $docx)
    {
        $path = $docx->build($study, $interpretations);
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'INTERPRETATION_DOCX_VIEW',
            'description' => "Informe en Word del estudio #{$study->id} ({$interpretations->count()} servicios)",
            'patient_id' => $study->patient_id, 'study_id' => $study->id,
            'model_type' => Interpretation::class, 'model_id' => $interpretations->count() === 1 ? $interpretations->first()->id : null,
            'new_values' => ['interpretation_ids' => $interpretations->pluck('id')->all()],
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return response()->download($path, $docx->filenameForStudy($study), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ])->deleteFileAfterSend();
    }
}
