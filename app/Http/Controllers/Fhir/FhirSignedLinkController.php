<?php

namespace App\Http\Controllers\Fhir;

use App\Domain\Fhir\FhirAudit;
use App\Domain\Fhir\FhirException;
use App\Domain\Fhir\FhirResponse;
use App\Http\Controllers\Controller;
use App\Models\FhirClient;
use App\Models\Study;
use App\Services\InterpretationPdfService;
use App\Support\PacsViewerGrant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enlaces firmados de 15 min que el nodo entrega dentro de sus recursos (contrato §Imagen):
 *  - el PDF del informe (DiagnosticReport.presentedForm.url);
 *  - el visor OHIF del nodo para un estudio (extensión visor-firmado de ImagingStudy). Es de UN SOLO USO
 *    y deja un permiso de visor atado a la sesión del navegador que lo abre (PacsViewerGrant).
 */
class FhirSignedLinkController extends Controller
{
    public function reportPdf(Request $request, int $study, InterpretationPdfService $pdfs): Response
    {
        $model = $this->sameHost($request) ? Study::with('patient')->find($study) : null;
        $reports = $model ? $pdfs->currentFor($model, approvedOnly: true) : collect();
        $client = FhirClient::find((int) $request->query('c'));
        if (! $model || $reports->isEmpty() || ! $client || $client->isDisabled()) {
            FhirAudit::record($request, 'pdf', 404, resource: 'DiagnosticReport', patientId: $model?->patient_id, client: $client);
            throw FhirException::notFound();
        }

        $pdf = $pdfs->buildForStudy($model, $reports);
        FhirAudit::record($request, 'pdf', 200, resource: 'DiagnosticReport', patientId: $model->patient_id, detail: ['estudio' => $model->id], client: $client);

        return FhirResponse::harden(response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$pdfs->filenameForStudy($model).'"',
        ]));
    }

    /** El enlace se firmó para ESTE host (varios centros comparten código y pueden compartir APP_KEY). */
    private function sameHost(Request $request): bool
    {
        return hash_equals(\App\Domain\Fhir\FhirContext::hostTag($request), (string) $request->query('h', ''));
    }

    public function viewer(Request $request, PacsViewerGrant $grants): RedirectResponse|Response
    {
        $study = $this->sameHost($request) ? Study::find((int) $request->query('s')) : null;
        $client = FhirClient::find((int) $request->query('c'));
        $uids = $study?->pacsUids() ?? [];

        // Un solo uso: la firma no vuelve a abrir el visor (otro navegador, reenvío del enlace).
        $once = Cache::add('fhir-visor:'.hash('sha256', (string) $request->query('signature')), 1, (int) config('fhir.signed_url_ttl_seconds', 900) + 60);
        if (! $study || $uids === [] || ! $client || $client->isDisabled() || ! $once) {
            FhirAudit::record($request, 'viewer', $once ? 404 : 403, resource: 'ImagingStudy', patientId: $study?->patient_id, client: $client);

            return FhirResponse::harden(response($once
                ? 'Este estudio no tiene imágenes disponibles.'
                : 'Este enlace del visor ya se usó. Pide uno nuevo desde el expediente.', $once ? 404 : 403));
        }

        $grant = $grants->issue($study->id, $uids[0], $request->session()->getId(), null, $uids);
        FhirAudit::record($request, 'viewer', 302, resource: 'ImagingStudy', patientId: $study->patient_id, detail: ['estudio' => $study->id], client: $client);

        return FhirResponse::harden(redirect()->route('pacs.viewer', ['t' => $grant]));
    }
}
