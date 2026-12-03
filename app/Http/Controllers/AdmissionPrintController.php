<?php

namespace App\Http\Controllers;

use App\Domain\Workflow\ExamProgress;
use App\Enums\WorkflowStage;
use App\Models\AuditLog;
use App\Models\ConsentForm;
use App\Models\Study;
use App\Support\Impresos\Pdf;
use App\Support\Impresos\PrintBrand;
use Illuminate\Http\Request;

/**
 * Impresos de la admisión (cédula 98): etiqueta del paciente para tubos, sobres y placas, con tantas copias
 * como pida el protocolo del estudio, y el consentimiento informado que pide el protocolo según el tipo de
 * estudio (contraste, resonancia u otro), con su texto y espacios de firma. Cada impresión queda en la
 * bitácora. A diferencia del sobre de resultados, no espera reporte: se imprimen al admitir.
 */
class AdmissionPrintController extends Controller
{
    /** Etiqueta de 100 × 50 mm (la misma impresora de etiquetas que la del sobre). */
    private const LABEL_PAPER = [0, 0, 283.46, 141.73];

    public function label(Request $request, Study $study, ExamProgress $progress)
    {
        $this->prepare($request, $study, 'Etiqueta de admisión impresa');
        $copies = max(1, (int) $progress->protocols($study)->max('label_copies'));

        return Pdf::fromView('pdf.etiqueta-admision', [
            'study' => $study,
            'patient' => $study->patient,
            'services' => $study->studyTypes->pluck('name')->join(', ', ' y '),
            'copies' => $copies,
            // Matriz 2, renglón 41: folio del estudio en Code 128 para buscarlo con el lector («EST-<folio>»).
            'barcode' => 'data:image/svg+xml;base64,'.base64_encode(\App\Support\Code128::svg('EST-'.$study->id, 30)),
            'doc' => PrintBrand::for($study->branch),
        ], self::LABEL_PAPER, pageNumbers: false)->stream("Etiqueta {$study->id}.pdf");
    }

    public function consent(Request $request, Study $study, string $type, ExamProgress $progress)
    {
        abort_unless(array_key_exists($type, ConsentForm::TYPES), 404);
        $protocol = $progress->protocols($study)->firstWhere('consent_type', $type);
        abort_unless($protocol !== null, 404);
        $this->prepare($request, $study, 'Consentimiento impreso: '.ConsentForm::TYPES[$type]);

        return Pdf::fromView('pdf.consentimiento-estudio', [
            'study' => $study,
            'patient' => $study->patient,
            'protocol' => $protocol,
            'title' => 'Consentimiento informado: '.mb_strtolower(ConsentForm::TYPES[$type]),
            'services' => $study->studyTypes->pluck('name')->join(', ', ' y '),
            'doc' => PrintBrand::for($study->branch),
        ])->stream("Consentimiento {$study->id}.pdf");
    }

    private function prepare(Request $request, Study $study, string $what): void
    {
        $this->authorize('view', $study);
        $this->ensureBranch($study->branch_id, 404);
        abort_if(WorkflowStage::for($study) === WorkflowStage::CANCELADO, 404);
        $study->load(['patient', 'studyTypes:id,name', 'branch', 'doctor:id,name', 'equipment:id,name,code']);

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'STUDY_LABEL_PRINT',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "{$what} (estudio #{$study->id})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
