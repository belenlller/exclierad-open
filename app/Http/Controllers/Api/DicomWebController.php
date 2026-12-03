<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Clinical\Services\LocalDicomService;
use App\Http\Controllers\Controller;
use App\Models\Study;
use App\Support\PacsViewerGrant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Proxy DICOMweb con rutas estándar QIDO-RS / WADO-RS.
 *
 * Compatible con OHIF Viewer v3 y cualquier cliente DICOMweb.
 * Soporta estudios en Google Healthcare API y estudios locales (ZIP en disco).
 */
class DicomWebController extends Controller
{
    public function __construct(
        private readonly LocalDicomService $localDicomService,
    ) {}

    // ── Launch (resuelve UID real para OHIF) ────────────────

    /**
     * GET /api/dicomweb/launch/{storedFileId}
     * Extrae el ZIP si es necesario, lee el UID DICOM real y lo cachea.
     * Retorna la URL para abrir OHIF con el UID correcto.
     */
    public function launch(Request $request, int $storedFileId): JsonResponse
    {
        // Los ZIP DICOM locales son del personal: un paciente no resuelve ni extrae archivos ajenos.
        abort_if($this->isRestricted(), 403, 'No autorizado.');
        // Tampoco el médico referente: `launch` extrae el ZIP y escribe caché; él solo lee por QIDO/WADO.
        abort_if(\App\Support\ReferrerImaging::isReferrer(Auth::guard('web')->user()), 403, 'No autorizado.');

        $localUid = "LOCAL-{$storedFileId}";
        $this->guardLocal($localUid);

        try {
            $resolved = $this->localDicomService->resolveStudy($localUid);
        } catch (\Throwable $e) {
            Log::error('Error resolviendo estudio DICOM para launch', [
                'stored_file_id' => $storedFileId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'error' => 'No se pudo acceder al archivo DICOM. Es posible que haya sido eliminado.',
            ], 404);
        }

        $realUid = array_key_first($resolved['index']['studies'] ?? []);

        if (! $realUid) {
            return response()->json([
                'error' => 'No se encontraron estudios DICOM en el archivo.',
            ], 404);
        }

        // Cache: UID real → LOCAL-{id} (24 horas), salvo que el UID ya sea de un estudio del PACS o de otro ZIP:
        // la caché es de todos y taparía sus imágenes (revisión de seguridad 2.0, I9).
        if (! \App\Domain\Pacs\Viewer\LocalUidMap::claim($realUid, $localUid)) {
            Log::warning('ZIP DICOM con el StudyInstanceUID de otro estudio: no se abre como local', ['stored_file_id' => $storedFileId]);

            return response()->json([
                'error' => 'Este archivo trae el mismo StudyInstanceUID que un estudio del PACS o que otro archivo DICOM: ábrelo desde el PACS o sube una copia con su propio UID.',
            ], 409);
        }

        // Pre-generar metadata completa para OHIF (async-safe, se cachea en disco)
        $this->localDicomService->buildMetadataCache($localUid);

        return response()->json([
            'study_instance_uid' => $realUid,
            'viewer_url' => "/ohif/viewer?StudyInstanceUIDs={$realUid}",
        ]);
    }

    // ── QIDO-RS ────────────────────────────────────────────

    /**
     * GET /api/dicomweb/studies
     * QIDO-RS: busca estudios por query params (StudyInstanceUID, PatientID, etc.)
     */
    public function studies(Request $request): JsonResponse|Response
    {
        $studyUid = $request->query('StudyInstanceUID');

        // Un paciente (cuenta o enlace firmado) solo ve estudios del PACS que le pertenecen: se
        // saltan las comprobaciones de estudios locales del staff.
        $isPatient = $this->isRestricted();

        // Verificar si es un UID local directo
        if (! $isPatient && $studyUid && LocalDicomService::isLocalUid((string) $studyUid)) {
            $this->guardLocal((string) $studyUid);

            return $this->dicomJsonResponse(
                $this->localDicomService->getStudyMetadataJson((string) $studyUid)
            );
        }

        // Verificar si es un UID real mapeado a un estudio local (cache de launch)
        $localUid = (! $isPatient && $studyUid) ? $this->resolveLocalUid((string) $studyUid) : null;
        if ($localUid) {
            $this->guardLocal($localUid);

            return $this->dicomJsonResponse(
                $this->localDicomService->getStudyMetadataJson($localUid)
            );
        }

        // Estudio no local → vive en el PACS externo (Orthanc del iMac): proxy QIDO.
        return $this->proxyPacsJson($request, 'studies');
    }

    /**
     * GET /api/dicomweb/studies/{studyUID}/series
     */
    public function series(Request $request, string $studyUID): JsonResponse|Response
    {
        $localUid = $this->toLocalUid($studyUID);
        if ($localUid) {
            return $this->dicomJsonResponse(
                $this->localDicomService->getSeriesMetadataJson($localUid)
            );
        }

        return $this->proxyPacsJson($request, "studies/{$studyUID}/series");
    }

    /**
     * GET /api/dicomweb/studies/{studyUID}/series/{seriesUID}/instances
     */
    public function instances(Request $request, string $studyUID, string $seriesUID): JsonResponse|Response
    {
        $localUid = $this->toLocalUid($studyUID);
        if ($localUid) {
            return $this->dicomJsonResponse(
                $this->localDicomService->getInstancesMetadataJson($localUid, $seriesUID)
            );
        }

        return $this->proxyPacsJson($request, "studies/{$studyUID}/series/{$seriesUID}/instances");
    }

    /**
     * GET /api/dicomweb/studies/{studyUID}/metadata
     */
    public function studyMetadata(Request $request, string $studyUID): JsonResponse|Response
    {
        $localUid = $this->toLocalUid($studyUID);
        if ($localUid) {
            $completeMetadata = $this->localDicomService->getCompleteStudyMetadata($localUid);

            if (! empty($completeMetadata)) {
                return $this->dicomJsonResponse($completeMetadata);
            }

            // Fallback mínimo si no hay metadata completa
            $resolved = $this->localDicomService->resolveStudy($localUid);
            $allInstances = [];
            foreach ($resolved['index']['studies'] ?? [] as $realStudyUid => $studyData) {
                foreach ($studyData['series'] ?? [] as $seriesUid => $seriesData) {
                    foreach ($seriesData['instances'] ?? [] as $sopUid => $instanceData) {
                        $allInstances[] = [
                            '0020000D' => ['vr' => 'UI', 'Value' => [$realStudyUid]],
                            '0020000E' => ['vr' => 'UI', 'Value' => [$seriesUid]],
                            '00080018' => ['vr' => 'UI', 'Value' => [$sopUid]],
                            '00080060' => ['vr' => 'CS', 'Value' => [$seriesData['modality'] ?? 'OT']],
                        ];
                    }
                }
            }

            return $this->dicomJsonResponse($allInstances);
        }

        return $this->proxyPacsJson($request, "studies/{$studyUID}/metadata");
    }

    /**
     * GET /api/dicomweb/studies/{studyUID}/series/{seriesUID}/metadata
     */
    public function seriesMetadata(Request $request, string $studyUID, string $seriesUID): JsonResponse|Response
    {
        $localUid = $this->toLocalUid($studyUID);
        if ($localUid) {
            return $this->dicomJsonResponse(
                $this->localDicomService->getInstancesMetadataJson($localUid, $seriesUID)
            );
        }

        return $this->proxyPacsJson($request, "studies/{$studyUID}/series/{$seriesUID}/metadata");
    }

    // ── WADO-RS ─────────────────────────────────────────────

    /**
     * GET /api/dicomweb/studies/{studyUID}/series/{seriesUID}/instances/{instanceUID}
     * Retorna el archivo .dcm binario.
     */
    public function retrieveInstance(Request $request, string $studyUID, string $seriesUID, string $instanceUID): StreamedResponse
    {
        $localUid = $this->toLocalUid($studyUID);
        if ($localUid) {
            return $this->streamLocalInstance($localUid, $seriesUID, $instanceUID);
        }

        return $this->proxyPacsBinary(
            $request,
            "studies/{$studyUID}/series/{$seriesUID}/instances/{$instanceUID}",
            'application/dicom; transfer-syntax=*'
        );
    }

    /**
     * GET /api/dicomweb/studies/{studyUID}/series/{seriesUID}/instances/{instanceUID}/frames/{frames}
     * WADO-RS RetrieveFrames: retorna pixel data como multipart/related.
     *
     * OHIF/Cornerstone3D pide este endpoint para obtener los pixel data.
     * Retornamos el archivo .dcm completo envuelto en multipart — Cornerstone
     * sabe extraer pixel data de un DICOM completo cuando se usa singlepart.
     */
    public function retrieveFrames(Request $request, string $studyUID, string $seriesUID, string $instanceUID, string $frames): StreamedResponse
    {
        $localUid = $this->toLocalUid($studyUID);
        if ($localUid) {
            return $this->streamLocalFrames($localUid, $seriesUID, $instanceUID);
        }

        return $this->proxyPacsBinary(
            $request,
            "studies/{$studyUID}/series/{$seriesUID}/instances/{$instanceUID}/frames/{$frames}",
            'multipart/related; type="application/octet-stream"'
        );
    }

    /**
     * GET /api/dicomweb/studies/{studyUID}/series/{seriesUID}/instances/{instanceUID}/bulk/{path}
     * WADO-RS BulkData: OHIF lo pide para PDF encapsulados, video y algunos atributos grandes. Los
     * `BulkDataURI` de la metadata ya vienen reescritos a esta ruta (ver DicomWebProxy::rewriteOrthancUrls).
     */
    public function retrieveBulk(Request $request, string $studyUID, string $seriesUID, string $instanceUID, string $path): StreamedResponse
    {
        return $this->proxyPacsBinary(
            $request,
            "studies/{$studyUID}/series/{$seriesUID}/instances/{$instanceUID}/bulk/{$path}",
            'multipart/related; type="application/octet-stream"'
        );
    }

    // ── Local streaming ─────────────────────────────────────

    private function streamLocalInstance(string $studyUID, string $seriesUID, string $instanceUID): StreamedResponse
    {
        $filePath = $this->localDicomService->getInstanceFilePath($studyUID, $seriesUID, $instanceUID);

        if ($filePath === null || ! is_file($filePath)) {
            abort(404, 'Archivo DICOM no encontrado.');
        }

        $fileSize = (int) filesize($filePath);

        return response()->stream(function () use ($filePath) {
            while (ob_get_level()) {
                ob_end_flush();
            }

            $fh = fopen($filePath, 'rb');
            if ($fh === false) {
                return;
            }

            try {
                while (! feof($fh)) {
                    echo fread($fh, 65536);
                    flush();
                }
            } finally {
                fclose($fh);
            }
        }, 200, [
            'Content-Type' => 'application/dicom',
            'Content-Length' => (string) $fileSize,
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * Retorna pixel data para WADO-RS RetrieveFrames como multipart/related.
     *
     * Para datos comprimidos (JPEG Lossless, etc.), incluye transfer-syntax
     * en el Content-Type de cada part para que Cornerstone3D sepa qué codec usar.
     * Para datos sin comprimir, retorna application/octet-stream.
     */
    private function streamLocalFrames(string $studyUID, string $seriesUID, string $instanceUID): StreamedResponse
    {
        $filePath = $this->localDicomService->getInstanceFilePath($studyUID, $seriesUID, $instanceUID);

        if ($filePath === null || ! is_file($filePath)) {
            abort(404, 'Archivo DICOM no encontrado.');
        }

        $pixelData = $this->localDicomService->extractFramePixelData($filePath);

        if ($pixelData !== null) {
            $body = $pixelData['data'];

            if ($pixelData['compressed']) {
                // Para datos comprimidos: multipart/related con transfer-syntax
                $transferSyntax = $this->localDicomService->getTransferSyntaxFromFile($filePath);
                $partContentType = $this->getMediaTypeForTransferSyntax($transferSyntax);
                $boundary = 'DICOMwebBoundary' . bin2hex(random_bytes(8));

                $multipartBody = "\r\n--{$boundary}\r\n"
                    . "Content-Type: {$partContentType}; transfer-syntax={$transferSyntax}\r\n"
                    . "\r\n"
                    . $body . "\r\n"
                    . "--{$boundary}--\r\n";

                return response()->stream(function () use ($multipartBody) {
                    echo $multipartBody;
                    flush();
                }, 200, [
                    'Content-Type' => "multipart/related; type=\"{$partContentType}\"; boundary=\"{$boundary}\"",
                    'Content-Length' => (string) strlen($multipartBody),
                    'Cache-Control' => 'private, max-age=3600',
                ]);
            }

            // Datos sin comprimir: application/octet-stream directo
            return response()->stream(function () use ($body) {
                echo $body;
                flush();
            }, 200, [
                'Content-Type' => 'application/octet-stream',
                'Content-Length' => (string) strlen($body),
                'Cache-Control' => 'private, max-age=3600',
            ]);
        }

        // Fallback: servir el DICOM completo
        Log::warning('No se pudo extraer pixel data, sirviendo DICOM completo como fallback', [
            'file' => $filePath,
        ]);

        return $this->streamLocalInstance($studyUID, $seriesUID, $instanceUID);
    }

    /**
     * Determina el media type DICOM para una Transfer Syntax UID.
     */
    private function getMediaTypeForTransferSyntax(string $transferSyntax): string
    {
        return match ($transferSyntax) {
            '1.2.840.10008.1.2.4.70' => 'image/dicom+jpeg',     // JPEG Lossless
            '1.2.840.10008.1.2.4.57' => 'image/dicom+jpeg',     // JPEG Lossless Process 14
            '1.2.840.10008.1.2.4.50' => 'image/jpeg',           // JPEG Baseline
            '1.2.840.10008.1.2.4.51' => 'image/jpeg',           // JPEG Extended
            '1.2.840.10008.1.2.4.90' => 'image/dicom+jp2',      // JPEG 2000 Lossless
            '1.2.840.10008.1.2.4.91' => 'image/dicom+jp2',      // JPEG 2000
            '1.2.840.10008.1.2.5'    => 'image/dicom+rle',      // RLE Lossless
            default => 'application/octet-stream',
        };
    }

    // ── Google Healthcare API Proxy ─────────────────────────

    private function proxyQidoStudies(Request $request): JsonResponse
    {
        $token = $this->healthcareService->getAccessToken();
        $baseUrl = $this->healthcareService->getDicomWebBaseUrl();

        $params = array_filter([
            'StudyInstanceUID' => $request->query('StudyInstanceUID'),
            'PatientID' => $request->query('PatientID'),
            'ModalitiesInStudy' => $request->query('ModalitiesInStudy'),
            'StudyDate' => $request->query('StudyDate'),
            'includefield' => 'all',
            'limit' => $request->query('limit', '100'),
            'offset' => $request->query('offset', '0'),
        ]);

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/dicom+json'])
            ->get("{$baseUrl}/studies", $params);

        if (! $response->successful()) {
            Log::warning('DicomWeb proxy QIDO studies failed', [
                'status' => $response->status(),
            ]);

            return $this->dicomJsonResponse([]);
        }

        $data = $response->json();

        return $this->dicomJsonResponse(is_array($data) ? $data : []);
    }

    private function proxyQidoSeries(string $studyUID): JsonResponse
    {
        $token = $this->healthcareService->getAccessToken();
        $baseUrl = $this->healthcareService->getDicomWebBaseUrl();

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/dicom+json'])
            ->get("{$baseUrl}/studies/{$studyUID}/series", ['includefield' => 'all']);

        if (! $response->successful()) {
            return $this->dicomJsonResponse([]);
        }

        $data = $response->json();

        return $this->dicomJsonResponse(is_array($data) ? $data : []);
    }

    private function proxyQidoInstances(string $studyUID, string $seriesUID): JsonResponse
    {
        $token = $this->healthcareService->getAccessToken();
        $baseUrl = $this->healthcareService->getDicomWebBaseUrl();

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/dicom+json'])
            ->get("{$baseUrl}/studies/{$studyUID}/series/{$seriesUID}/instances", ['includefield' => 'all']);

        if (! $response->successful()) {
            return $this->dicomJsonResponse([]);
        }

        $data = $response->json();

        return $this->dicomJsonResponse(is_array($data) ? $data : []);
    }

    private function proxyQidoStudyMetadata(string $studyUID): JsonResponse
    {
        $token = $this->healthcareService->getAccessToken();
        $baseUrl = $this->healthcareService->getDicomWebBaseUrl();

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/dicom+json'])
            ->get("{$baseUrl}/studies/{$studyUID}/metadata");

        if (! $response->successful()) {
            return $this->dicomJsonResponse([]);
        }

        $data = $response->json();

        return $this->dicomJsonResponse(is_array($data) ? $data : []);
    }

    private function proxyQidoSeriesMetadata(string $studyUID, string $seriesUID): JsonResponse
    {
        $token = $this->healthcareService->getAccessToken();
        $baseUrl = $this->healthcareService->getDicomWebBaseUrl();

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/dicom+json'])
            ->get("{$baseUrl}/studies/{$studyUID}/series/{$seriesUID}/metadata");

        if (! $response->successful()) {
            return $this->dicomJsonResponse([]);
        }

        $data = $response->json();

        return $this->dicomJsonResponse(is_array($data) ? $data : []);
    }

    private function proxyWadoRs(string $studyUID, string $seriesUID, string $instanceUID): StreamedResponse
    {
        $token = $this->healthcareService->getAccessToken();
        $url = $this->healthcareService->getWadoRsUrl($studyUID, $seriesUID, $instanceUID);

        $response = Http::timeout(60)
            ->withToken($token)
            ->withHeaders(['Accept' => 'application/dicom; transfer-syntax=*'])
            ->get($url);

        if (! $response->successful()) {
            Log::error('DicomWeb WADO-RS proxy failed', [
                'status' => $response->status(),
                'study_uid' => $studyUID,
            ]);
            abort(502, 'Error obteniendo instancia DICOM desde Healthcare API.');
        }

        $body = $response->body();

        return response()->stream(function () use ($body) {
            echo $body;
        }, 200, [
            'Content-Type' => 'application/dicom',
            'Content-Length' => (string) strlen($body),
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    private function proxyWadoRsFrames(string $studyUID, string $seriesUID, string $instanceUID, string $frames): StreamedResponse
    {
        $token = $this->healthcareService->getAccessToken();
        $baseUrl = $this->healthcareService->getDicomWebBaseUrl();
        $url = "{$baseUrl}/studies/{$studyUID}/series/{$seriesUID}/instances/{$instanceUID}/frames/{$frames}";

        $response = Http::timeout(60)
            ->withToken($token)
            ->withHeaders(['Accept' => 'multipart/related; type="application/octet-stream"'])
            ->get($url);

        if (! $response->successful()) {
            Log::error('DicomWeb WADO-RS frames proxy failed', [
                'status' => $response->status(),
                'study_uid' => $studyUID,
            ]);
            abort(502, 'Error obteniendo frames DICOM desde Healthcare API.');
        }

        $body = $response->body();
        $contentType = $response->header('Content-Type') ?: 'multipart/related; type="application/octet-stream"';

        return response()->stream(function () use ($body) {
            echo $body;
        }, 200, [
            'Content-Type' => $contentType,
            'Content-Length' => (string) strlen($body),
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    // ── Healthcare API safe wrapper ─────────────────────────

    /**
     * Intenta ejecutar un proxy a Google Healthcare API.
     * Retorna null si la API no está configurada o si falla (credenciales, red, etc.)
     */
    private function tryHealthcareProxy(callable $fn): mixed
    {
        // ExclieRAD: no usa Google Healthcare — siempre el proxy DICOMweb local.
        return null;
    }

    // ── Proxy al PACS externo (Orthanc nativo del iMac) ─────
    // Cuando el StudyInstanceUID NO es local (LOCAL-/LEGACY-), el estudio vive en el
    // Orthanc del iMac: se proxea su DICOMweb inyectando la basic-auth server-side, para
    // que el OHIF del sistema (mismo origen, sesión autenticada) lo renderice sin exponer credenciales.

    /**
     * StudyInstanceUID que pide la petición: el del sub-path DICOMweb o, en QIDO de estudios, los del query
     * (OHIF puede mandar varios separados por coma). Vacío = listar el PACS.
     *
     * @return list<string>
     */
    private function pacsStudyUidsFrom(Request $request, string $subPath): array
    {
        // El segmento completo: "1.2.3abc" no debe pasar por "1.2.3".
        if (preg_match('#^studies/([^/]+)#', $subPath, $m)) {
            return [$m[1]];
        }

        $uid = $request->query('StudyInstanceUID');

        return is_string($uid) ? array_values(array_filter(array_map('trim', explode(',', $uid)))) : [];
    }

    /**
     * Control de acceso al PACS:
     *  - el personal (guard web) con el permiso `ver-imagenes`: los médicos, Admin y Dirección ven todo;
     *    los demás puestos, solo los UID de estudios de su sede (ImagingScope), y no listan el PACS. Sin el
     *    permiso (dependencia, médico referente), 403;
     *  - una cuenta de paciente (guard 'patient') solo ve estudios de SUS expedientes: StudyInstanceUID
     *    principal o ligado desde el PACS (`pacs_study_links`) de un estudio de un patient_id accesible;
     *  - un enlace firmado del portal (AuthorizeImagingAccess → `pacs_grant`) solo abre los UID de SU estudio.
     * Sin UID (listar el PACS) siempre es 403 para pacientes.
     *
     * @param  list<string>  $studyUids
     */
    private function assertPacsAccess(array $studyUids): void
    {
        if (Auth::guard('web')->check()) {
            $staff = Auth::guard('web')->user();
            // Médico referente (numerales 14 y 66): su propia regla, nunca la del personal.
            if (\App\Support\ReferrerImaging::isReferrer($staff)) {
                $this->assertReferrerAccess($staff, $studyUids);

                return;
            }
            abort_unless(Gate::forUser($staff)->allows('ver-imagenes'), 403, 'Tu puesto no tiene acceso a las imágenes del PACS.');
            // Listar el PACS (QIDO sin StudyInstanceUID) no se permite a NADIE, ni a quien ve todas las
            // sedes: el visor siempre abre un estudio concreto. Sin esto, cualquier sesión del personal
            // enumeraba el Orthanc completo (nombres, fechas de nacimiento y estudios de todos).
            abort_if($studyUids === [], 403, 'Abre un estudio concreto: no se puede listar el PACS.');
            if (! \App\Support\ImagingScope::seesAll($staff)) {
                foreach ($studyUids as $uid) {
                    abort_unless(\App\Support\ImagingScope::allowsUid($staff, $uid), 403, 'Solo se ven las imágenes de tu sede.');
                }
            }

            return; // staff clínico
        }

        if ($studyUids === []) {
            abort(403, 'No autorizado para ver estas imágenes.');
        }

        if (Auth::guard('patient')->check()) {
            $ids = Auth::guard('patient')->user()->accessiblePatientIds();
            $mine = fn (string $uid) => $ids && Study::withPacsUid($uid)->whereIn('patient_id', $ids)->exists();
            if (collect($studyUids)->every($mine)) {
                return;
            }
        }

        $grant = request()->attributes->get('pacs_grant');
        if (is_array($grant) && array_diff($studyUids, PacsViewerGrant::uidsOf($grant)) === []) {
            return;
        }

        abort(403, 'No autorizado para ver estas imágenes.');
    }

    /**
     * Médico referente: con su permiso encendido (ReferrerImaging::allows) y solo los UID ligados a estudios
     * que él envió. Sin el permiso, 403 como siempre. Listar el PACS, 403. Un UID ajeno, 403 y queda anotado
     * el intento; lo suyo queda anotado una vez por estudio y sesión.
     *
     * @param  list<string>  $studyUids
     */
    private function assertReferrerAccess(\App\Models\User $user, array $studyUids): void
    {
        abort_unless(\App\Support\ReferrerImaging::allows($user), 403, 'Tu puesto no tiene acceso a las imágenes del PACS.');
        abort_if($studyUids === [], 403, 'Abre un estudio concreto: no se puede listar el PACS.');
        foreach ($studyUids as $uid) {
            if (! \App\Support\ReferrerImaging::allowsUid($user, $uid)) {
                \App\Support\ReferrerImaging::recordDicomWeb(request(), $user, [$uid], false);
                abort(403, 'Solo se ven las imágenes de los estudios que usted envió.');
            }
        }
        \App\Support\ReferrerImaging::recordDicomWeb(request(), $user, $studyUids, true);
    }

    /** Paciente (cuenta o enlace firmado), no personal clínico: nunca ve los estudios locales del staff. */
    private function isRestricted(): bool
    {
        return ! Auth::guard('web')->check();
    }

    /**
     * Proxy QIDO-RS / metadata (application/dicom+json) al Orthanc del iMac.
     *
     * El cuerpo pasa sin decodificar (C-4 de la prueba de carga): decodificarlo en PHP pedía ~19 veces el
     * tamaño del JSON, y la metadata de una angiotomografía de más de 4,000 cortes (~25 MB) pasaba del
     * `memory_limit` y daba 500. Solo se reescriben las direcciones de Orthanc (DicomWebProxy).
     */
    private function proxyPacsJson(Request $request, string $subPath): JsonResponse|Response
    {
        $this->assertNoDotSegments($subPath);
        $this->assertPacsAccess($this->pacsStudyUidsFrom($request, $subPath));

        $body = app(\App\Domain\Pacs\DicomWebProxy::class)
            ->json($request, $subPath, $request->getSchemeAndHttpHost().'/api/dicomweb/');

        if ($body === null) {
            return $this->dicomJsonResponse([]);
        }
        $headers = ['Content-Type' => 'application/dicom+json', 'Vary' => 'Accept-Encoding'];
        // Poco ancho de banda (cédula 62): gzip si está encendido y el navegador lo acepta.
        if (config('viewer.gzip_metadata') && strlen($body) > 1024
            && str_contains(strtolower((string) $request->header('Accept-Encoding')), 'gzip')) {
            $body = gzencode($body, 5);
            $headers['Content-Encoding'] = 'gzip';
        }

        return new Response($body, 200, $headers);
    }

    /** Proxy WADO-RS (binario / multipart) al Orthanc, preservando el Content-Type. */
    private function proxyPacsBinary(Request $request, string $subPath, string $defaultAccept): StreamedResponse
    {
        $this->assertNoDotSegments($subPath);
        $this->assertPacsAccess($this->pacsStudyUidsFrom($request, $subPath));

        return app(\App\Domain\Pacs\DicomWebProxy::class)->binary($request, $subPath, $defaultAccept);
    }

    /**
     * Un UID «.» o «..» (también %2E%2E) no es un UID: llegaba al Orthanc como `studies/../series` y, si el servidor
     * resuelve el segmento, listaba el PACS completo a quien ve todas las sedes, que es lo que assertPacsAccess
     * prohíbe. Los UID DICOM son dígitos y puntos; ningún segmento válido es solo puntos.
     */
    private function assertNoDotSegments(string $subPath): void
    {
        foreach (explode('/', $subPath) as $segment) {
            abort_if($segment === '' || trim($segment, '.') === '', 404);
        }
    }

    // ── UID Resolution ───────────────────────────────────────

    /**
     * Convierte un UID (real o LOCAL-*) al formato LOCAL-{id} si es local.
     * Retorna null si no es un estudio local.
     */
    private function toLocalUid(string $uid): ?string
    {
        // Un paciente (cuenta o enlace firmado) NUNCA resuelve estudios locales del staff:
        // siempre cae al proxy PACS, que valida que el estudio sea suyo (assertPacsAccess).
        if ($this->isRestricted()) {
            return null;
        }

        $local = LocalDicomService::isLocalUid($uid) ? $uid : $this->resolveLocalUid($uid);
        if ($local !== null) {
            $this->guardLocal($local);
        }

        return $local;
    }

    /**
     * DICOM subido a un estudio (LOCAL-{id} / LEGACY-{id}): la misma regla que el PACS (assertPacsAccess):
     * el permiso `ver-imagenes` y el alcance por sede (ImagingScope). Recepción y técnicos solo abren los de
     * estudios de su unidad; un puesto sin el permiso (por ejemplo Dependencia) no abre ninguno, aunque sea
     * de su sede.
     */
    private function guardLocal(string $localUid): void
    {
        $id = (int) preg_replace('/^(LOCAL|LEGACY)-/', '', $localUid);
        $study = \App\Models\StudyImage::query()->find($id)?->study;
        // Médico referente: solo el DICOM subido a un estudio que él envió y con su permiso encendido.
        $staff = Auth::guard('web')->user();
        if (\App\Support\ReferrerImaging::isReferrer($staff)) {
            if (! \App\Support\ReferrerImaging::allowsStudy($staff, $study)) {
                if (\App\Support\ReferrerImaging::allows($staff)) {
                    \App\Support\ReferrerImaging::recordDicomWeb(request(), $staff, [$localUid], false, $study);
                }
                abort(403, 'Solo se ven las imágenes de los estudios que usted envió.');
            }
            \App\Support\ReferrerImaging::recordDicomWeb(request(), $staff, [$localUid], true, $study);

            return;
        }
        abort_unless($staff !== null && Gate::forUser($staff)->allows('ver-imagenes'), 403, 'Tu puesto no tiene acceso a las imágenes del PACS.');
        if ($study && ! \App\Support\ImagingScope::allowsStudy($staff, $study)) {
            abort(403, 'Solo se ven las imágenes de tu sede.');
        }
    }

    /**
     * Busca en cache si un UID DICOM real corresponde a un estudio local.
     */
    private function resolveLocalUid(string $realUid): ?string
    {
        // Nunca tapa un UID del PACS (I9).
        return \App\Domain\Pacs\Viewer\LocalUidMap::resolve($realUid);
    }

    // ── Helpers ──────────────────────────────────────────────

    private function dicomJsonResponse(array $data): JsonResponse
    {
        return response()->json($data, 200, [
            'Content-Type' => 'application/dicom+json',
        ]);
    }
}
