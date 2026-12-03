<?php

namespace App\Http\Controllers;

use App\Enums\StudyStatus;
use App\Models\AuditLog;
use App\Models\Study;
use App\Support\Impresos\Pdf;
use App\Support\Impresos\PrintBrand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * PA-08: etiqueta del sobre y carátula del CD de un estudio aprobado. Impresos v2: marca de la SEDE del estudio (PrintBrand).
 * Cada impresión queda en audit_log (acceso a datos del paciente).
 */
class StudyLabelController extends Controller
{
    /** Etiqueta de 100 × 50 mm (la misma impresora de etiquetas que las de biopsia). */
    private const ENVELOPE_PAPER = [0, 0, 283.46, 141.73];

    /** Carátula de CD de 120 × 120 mm (inserto de la caja). */
    private const CD_PAPER = [0, 0, 340.16, 340.16];

    public function envelope(Request $request, Study $study)
    {
        $data = $this->prepare($request, $study, 'Etiqueta del sobre impresa');

        return Pdf::fromView('pdf.etiqueta-sobre', $data, self::ENVELOPE_PAPER, pageNumbers: false)
            ->stream("Sobre {$study->id}.pdf");
    }

    public function cdCover(Request $request, Study $study)
    {
        $data = $this->prepare($request, $study, 'Carátula de CD impresa');

        return Pdf::fromView('pdf.caratula-cd', $data, self::CD_PAPER, pageNumbers: false)
            ->stream("CD {$study->id}.pdf");
    }

    /** @return array<string, mixed> */
    private function prepare(Request $request, Study $study, string $what): array
    {
        $this->authorize('viewResults', $study);
        // Hemodiálisis (BM-20): una sesión no lleva sobre de resultados ni CD.
        abort_if(\App\Support\Hemodialysis::enabled(), 404);
        // Solo lo que ya tiene reporte firmado (Aprobado, Retraso o Entregado), como la entrega.
        abort_unless(in_array($study->status, [StudyStatus::APROBADO, StudyStatus::RETRASO, StudyStatus::ENTREGADO], true), 404);
        $study->load(['patient', 'payer:id,name', 'doctor:id,name', 'radiologist:id,name', 'studyTypes:id,name', 'branch']);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'STUDY_LABEL_PRINT',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "{$what} (estudio #{$study->id})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return [
            'study' => $study,
            'patient' => $study->patient,
            'services' => $study->studyTypes->pluck('name')->join(', ', ' y '),
            'doc' => PrintBrand::for($study->branch),
        ];
    }
}
