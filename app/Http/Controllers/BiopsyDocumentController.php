<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsBiopsyStudy;
use App\Models\BiopsyProcedure;
use App\Models\BiopsySpecimen;
use App\Models\PathologyShipment;
use App\Models\Study;
use App\Services\BiopsyResultPdfService;
use App\Support\Impresos\Pdf;
use App\Support\Impresos\Qr;
use Illuminate\Http\Request;

/**
 * Biopsias — impresos con la marca de la sede (Impresos v2: App\Support\Impresos): nota del
 * procedimiento (NOM-004), etiquetas de las muestras con QR y hoja de envío a patología. Cada
 * impresión deja rastro en audit_log (acceso a PHI). dompdf: layout con tablas, sin flex.
 */
class BiopsyDocumentController extends Controller
{
    use GuardsBiopsyStudy;

    /** Etiqueta de 100 × 50 mm (impresora de etiquetas), una por página. */
    private const LABEL_PAPER = [0, 0, 283.46, 141.73];

    public function notePdf(Request $request, Study $study)
    {
        $this->guardStudy($request, $study);
        $procedure = $study->biopsyProcedure;
        $note = $procedure?->currentNote();
        abort_unless($note, 404);

        $this->audit($request, $study, 'BIOPSY_PDF', "Nota del procedimiento {$procedure->folio} v{$note->version} impresa");

        // Misma vista y datos que el resultado que se entrega al paciente (incluye resultado y correlación).
        return Pdf::fromView('pdf.biopsy-note', app(BiopsyResultPdfService::class)->viewData($study, $note))
            ->stream("Nota {$procedure->folio}.pdf");
    }

    public function labelsPdf(Request $request, Study $study)
    {
        $this->guardStudy($request, $study);
        $procedure = $study->biopsyProcedure;
        abort_unless($procedure && $procedure->specimens()->exists(), 404);

        $study->load(['patient', 'branch']);
        $this->audit($request, $study, 'BIOPSY_PDF', "Etiquetas de las muestras {$procedure->folio} impresas");

        return Pdf::fromView('pdf.biopsy-labels', [
            'patient' => $study->patient,
            'procedure' => $procedure,
            'branch' => $study->branch,
            'labels' => $procedure->specimens->map(fn (BiopsySpecimen $s) => [
                'specimen' => $s,
                'qr' => Qr::dataUri($s->code, 160),
            ]),
        ], self::LABEL_PAPER, pageNumbers: false)->stream("Etiquetas {$procedure->folio}.pdf");
    }

    public function shipmentPdf(Request $request, PathologyShipment $shipment)
    {
        $study = $shipment->procedure->study;
        $this->guardStudy($request, $study);
        $study->load(['patient', 'doctor', 'studyTypes', 'branch']);
        $shipment->load(['lab', 'sender', 'specimens']);
        $this->audit($request, $study, 'BIOPSY_PDF', "Hoja de envío {$shipment->folio} impresa");

        return Pdf::fromView('pdf.pathology-shipment', [
            'study' => $study,
            'patient' => $study->patient,
            'procedure' => $shipment->procedure,
            'shipment' => $shipment,
            'qr' => Qr::dataUri($shipment->folio, 160),
        ])->stream("Envio {$shipment->folio}.pdf");
    }
}
