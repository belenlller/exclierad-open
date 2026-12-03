<?php

namespace App\Domain\Fhir;

use App\Domain\Pacs\DicomWebProxy;
use App\Enums\StudyStatus;
use App\Models\Study;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * /fhir/r4/dicomweb/… — el `endpoint` de ImagingStudy. Mismo Bearer que el resto del nodo, consentimiento
 * vigente del paciente del estudio y StudyInstanceUID EXPLÍCITO: un QIDO sin UID (listar el PACS) es 403.
 * La puerta de emergencia no abre imágenes. Orthanc nunca se publica: este proxy inyecta su credencial.
 */
final class FhirDicomWeb
{
    private const UID = '[0-9.]{1,64}';

    /** Rutas de metadata (application/dicom+json). */
    private const JSON_ROUTES = [
        '#^studies$#',
        '#^studies/('.self::UID.')/series$#',
        '#^studies/('.self::UID.')/metadata$#',
        '#^studies/('.self::UID.')/series/'.self::UID.'/metadata$#',
        '#^studies/('.self::UID.')/series/'.self::UID.'/instances$#',
    ];

    /** Rutas binarias → Accept por omisión. */
    private const BINARY_ROUTES = [
        '#^studies/('.self::UID.')/series/'.self::UID.'/instances/'.self::UID.'$#' => 'application/dicom; transfer-syntax=*',
        '#^studies/('.self::UID.')/series/'.self::UID.'/instances/'.self::UID.'/frames/[0-9,]{1,64}$#' => 'multipart/related; type="application/octet-stream"',
        '#^studies/('.self::UID.')/series/'.self::UID.'/instances/'.self::UID.'/bulk/[0-9A-Fa-f]{8}(/[0-9]+/[0-9A-Fa-f]{8})*$#' => 'multipart/related; type="application/octet-stream"',
    ];

    public function __construct(
        private readonly ConsentGate $gate,
        private readonly DicomWebProxy $proxy,
    ) {}

    public function handle(Request $request, string $path): BaseResponse
    {
        $ctx = FhirContext::of($request);
        $path = trim($path, '/');

        [$isJson, $accept, $pathUid] = $this->classify($path);
        $uids = $pathUid !== null ? [$pathUid] : $this->queryUids($request);

        $patientId = null;
        try {
            if ($uids === []) {
                throw FhirException::forbidden('Se requiere StudyInstanceUID: el PACS no se lista.');
            }
            foreach ($uids as $uid) {
                $study = Study::withPacsUid($uid)->where('status', '!=', StudyStatus::CANCELADO->value)->with('patient')->first();
                $access = $study?->patient ? $this->gate->decide($ctx, $study->patient) : null;
                $patientId ??= $study?->patient_id;
                if ($access === null) {
                    throw FhirException::notFound();
                }
                if ($access === ConsentGate::BREAK_GLASS) {
                    throw FhirException::forbidden('La puerta de emergencia no abre imágenes.');
                }
            }
        } catch (FhirException $e) {
            FhirAudit::record($request, 'dicomweb', $e->status, $ctx, 'ImagingStudy', $patientId, null, ['ruta' => $this->kind($path)]);
            throw $e;
        }

        // Metadata y QIDO quedan en la bitácora; los cuadros (frames) de un estudio ya autorizado, no (serían
        // miles por estudio y no agregan quién ni qué).
        if ($isJson) {
            FhirAudit::record($request, 'dicomweb', 200, $ctx, 'ImagingStudy', $patientId, ConsentGate::CONSENT, ['ruta' => $this->kind($path)]);
            $body = $this->proxy->json($request, $path, FhirContext::baseUrl($request).'/fhir/r4/dicomweb/');

            return new Response($body ?? '[]', 200, ['Content-Type' => 'application/dicom+json']);
        }

        return $this->proxy->binary($request, $path, $accept);
    }

    /** @return array{0: bool, 1: string, 2: ?string} [¿json?, accept, uid del path] */
    private function classify(string $path): array
    {
        foreach (self::JSON_ROUTES as $re) {
            if (preg_match($re, $path, $m)) {
                return [true, 'application/dicom+json', $m[1] ?? null];
            }
        }
        foreach (self::BINARY_ROUTES as $re => $accept) {
            if (preg_match($re, $path, $m)) {
                return [false, $accept, $m[1]];
            }
        }

        throw FhirException::notFound();
    }

    /** @return list<string> */
    private function queryUids(Request $request): array
    {
        $raw = $request->query('StudyInstanceUID');
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }
        $uids = array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)))));
        if (count($uids) > 12) {
            throw FhirException::invalid('Demasiados StudyInstanceUID en una sola consulta.');
        }
        foreach ($uids as $uid) {
            if (! preg_match('/^'.self::UID.'$/', $uid)) {
                throw FhirException::invalid('StudyInstanceUID con formato inválido.');
            }
        }

        return $uids;
    }

    private function kind(string $path): string
    {
        return match (true) {
            $path === 'studies' => 'qido-studies',
            str_ends_with($path, '/metadata') => 'metadata',
            str_ends_with($path, '/series') => 'qido-series',
            str_ends_with($path, '/instances') => 'qido-instances',
            default => 'wado',
        };
    }
}
