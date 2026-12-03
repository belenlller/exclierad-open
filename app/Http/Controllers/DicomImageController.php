<?php

namespace App\Http\Controllers;

use App\Domain\Clinical\Services\DicomImageService;
use App\Models\Study;
use App\Models\StudyImage;
use App\Support\StudyAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

/**
 * Imágenes DICOM de un estudio (módulo de Interpretaciones). Subir ZIP → GCS + PNGs derivados,
 * listar y servir las imágenes para el visor. PHI: solo roles que ven interpretaciones.
 */
class DicomImageController extends Controller
{
    /** Lista las cargas DICOM listas de un estudio (con las URLs de sus PNG). */
    public function index(Study $study): JsonResponse
    {
        // Por sede (ImagingScope): los médicos ven todas; los demás puestos, solo las de su unidad.
        abort_unless(\App\Support\ImagingScope::allowsStudy(request()->user(), $study), 404);
        $images = $study->images()->where('status', 'ready')->latest()->get()
            ->map(fn (StudyImage $img) => $this->present($img));

        return response()->json(['images' => $images]);
    }

    // ── Subida por partes (chunked) para DICOM grandes (hasta 2 GB) ──────────────

    /** Inicia una sesión de carga: devuelve uuid + tamaño de chunk. */
    public function initUpload(Request $request, Study $study, DicomImageService $svc): JsonResponse
    {
        $v = $request->validate([
            'file_name' => ['required', 'string', 'max:255'],
            'size_bytes' => ['required', 'integer', 'min:1', 'max:'.DicomImageService::MAX_BYTES],
            'total_chunks' => ['required', 'integer', 'min:1', 'max:5000'],
        ]);
        $this->assertAttends($request, $study);

        // Demo público: «Adjuntar DICOM» apagado o con tope diario para las cuentas demo; reserva de disco para
        // todos (UploadQuota). Aquí solo se revisa; lo que cuenta son los bytes que de verdad llegan por parte.
        abort_unless(\App\Support\UploadQuota::allows($request->user(), \App\Support\UploadQuota::DICOM), 403, 'En el demo público no se adjuntan archivos DICOM; los estudios de demostración ya están en el PACS.');
        \App\Support\UploadQuota::assertFileSize($request->user(), 'dicom', (int) $v['size_bytes']);
        abort_if((int) $v['size_bytes'] > \App\Support\UploadQuota::remaining($request->user(), \App\Support\UploadQuota::DICOM), 429, 'El archivo pasa de lo que el demo permite subir hoy.');
        abort_unless(\App\Support\DiskSpace::fits(storage_path('app'), (int) $v['size_bytes']), 507, 'El servidor no tiene espacio libre suficiente; intenta más tarde.');

        $img = $svc->initUpload($study, $v['file_name'], (int) $v['size_bytes'], (int) $v['total_chunks'], Auth::id());

        return response()->json([
            'upload_uuid' => $img->upload_uuid,
            'chunk_size' => DicomImageService::CHUNK_SIZE,
            'total_chunks' => $img->total_chunks,
        ]);
    }

    /** Recibe un chunk individual. */
    public function uploadChunk(Request $request, Study $study, DicomImageService $svc): JsonResponse
    {
        $v = $request->validate([
            'upload_uuid' => ['required', 'uuid'],
            'chunk_index' => ['required', 'integer', 'min:0'],
            'chunk' => ['required', 'file', 'max:33000'], // ~32 MB tope de chunk
        ]);
        $this->assertAttends($request, $study);

        $img = StudyImage::where('upload_uuid', $v['upload_uuid'])->where('study_id', $study->id)->firstOrFail();
        abort_if($img->status === 'ready', 409, 'La carga ya fue completada.');
        // Las partes de una carga son suyas: nadie más sube a la carga de otra cuenta (el uuid llega del navegador).
        abort_unless((int) $img->uploaded_by === (int) $request->user()->id, 404);
        abort_if((int) $v['chunk_index'] >= (int) $img->total_chunks, 422, 'Parte fuera de la carga.');

        \App\Support\UploadQuota::consume($request->user(), \App\Support\UploadQuota::DICOM, (int) $request->file('chunk')->getSize());
        $count = $svc->receiveChunk($img, (int) $v['chunk_index'], $request->file('chunk'));

        return response()->json([
            'uploaded_chunks' => $count,
            'total_chunks' => $img->total_chunks,
            'progress' => (int) floor(($count / max(1, (int) $img->total_chunks)) * 100),
        ]);
    }

    /** Ensambla los chunks y procesa (PNG). */
    public function completeUpload(Request $request, Study $study, DicomImageService $svc): JsonResponse
    {
        $v = $request->validate(['upload_uuid' => ['required', 'uuid']]);
        $this->assertAttends($request, $study);
        $img = StudyImage::where('upload_uuid', $v['upload_uuid'])->where('study_id', $study->id)->firstOrFail();

        try {
            $img = $svc->completeUpload($img);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'No se pudo procesar el DICOM. '.$e->getMessage()], 422);
        }

        return response()->json(['image' => $this->present($img)]);
    }

    /**
     * Importa un estudio desde PACS ONLINE (Eva/Eden): solo guarda el enlace web al visor externo.
     * No descarga el estudio (igual que Exclie); el médico lo abre con "Abrir enlace" en pestaña nueva.
     */
    public function importPacs(Request $request, Study $study): JsonResponse
    {
        $v = $request->validate([
            'pacs_url' => ['required', 'url', 'max:1024'],
        ]);
        $this->assertAttends($request, $study);

        $host = parse_url($v['pacs_url'], PHP_URL_HOST) ?: 'PACS';

        $img = StudyImage::create([
            'study_id' => $study->id,
            'status' => 'ready',
            'pacs_url' => $v['pacs_url'],
            'original_name' => "Enlace PACS: {$host}",
            'modality' => 'PACS',
            'image_count' => 0,
            'uploaded_by' => Auth::id(),
        ]);

        return response()->json(['image' => $this->present($img)]);
    }

    /**
     * Vincula el estudio a su StudyInstanceUID en el PACS Exclie (Orthanc del iMac).
     * El visor OHIF embebido usa este UID; el proxy DICOMweb sirve las imágenes.
     */
    public function linkPacsUid(Request $request, Study $study): JsonResponse
    {
        $v = $request->validate([
            'pacs_study_uid' => ['required', 'string', 'max:128', 'regex:/^[0-9.]+$/'],
        ]);
        // Ligar el estudio a otro UID decide qué imágenes abre (personal, portal y referente): solo sobre un
        // estudio a su cargo. Antes cualquier id de estudio, de cualquier unidad.
        $this->assertAttends($request, $study);

        $study->update(['pacs_study_uid' => $v['pacs_study_uid']]);

        return response()->json(['pacs_study_uid' => $study->pacs_study_uid]);
    }

    /**
     * Materializa cortes PNG del estudio del PACS (ExcliePACS) para el Apoyo IA (MedGemma) y las
     * miniaturas — sin subir un ZIP. Crea/actualiza un StudyImage con las imágenes renderizadas.
     */
    public function pacsPrepare(Study $study, \App\Domain\Clinical\Services\PacsImageService $svc): JsonResponse
    {
        $this->assertAttends(request(), $study);
        abort_unless((bool) $study->pacs_study_uid, 422, 'El estudio no está vinculado a un estudio del PACS.');

        $img = $svc->prepareForStudy($study);

        if (! $img) {
            return response()->json([
                'error' => 'No se pudieron obtener imágenes del PACS para este estudio (¿sin píxeles servibles?).',
            ], 422);
        }

        return response()->json(['image' => $this->present($img)]);
    }

    /** Sube un ZIP DICOM, lo guarda y deriva los PNG. */
    public function upload(Request $request, Study $study, DicomImageService $svc): JsonResponse
    {
        $request->validate([
            'dicom' => ['required', 'file', 'max:512000'], // 500 MB
        ]);
        $this->assertAttends($request, $study);

        \App\Support\UploadQuota::assertFileSize($request->user(), 'dicom', (int) $request->file('dicom')->getSize());
        \App\Support\UploadQuota::consume($request->user(), \App\Support\UploadQuota::DICOM, (int) $request->file('dicom')->getSize());

        try {
            $img = $svc->storeZip($study, $request->file('dicom'), Auth::id());
        } catch (\Throwable $e) {
            return response()->json(['error' => 'No se pudo procesar el DICOM. '.$e->getMessage()], 422);
        }

        return response()->json(['image' => $this->present($img)]);
    }

    /** Stream de un PNG derivado (sirve para disco gcs y local). */
    public function serveImage(StudyImage $studyImage, int $idx)
    {
        abort_unless($studyImage->study && \App\Support\ImagingScope::allowsStudy(request()->user(), $studyImage->study), 404);
        $paths = $studyImage->png_paths ?? [];
        abort_unless(isset($paths[$idx]), 404);

        $disk = Storage::disk($studyImage->disk);
        abort_unless($disk->exists($paths[$idx]), 404);

        // Los PNG derivados del DICOM, o un JPEG guardado tal cual.
        $isJpeg = in_array(strtolower(pathinfo($paths[$idx], PATHINFO_EXTENSION)), ['jpg', 'jpeg'], true);

        return response($disk->get($paths[$idx]), 200, [
            'Content-Type' => $isJpeg ? 'image/jpeg' : 'image/png',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /** Elimina una carga DICOM (o enlace PACS) y sus archivos en disco. Solo admin (ruta gateada). */
    public function destroy(Study $study, StudyImage $studyImage): JsonResponse
    {
        abort_unless($studyImage->study_id === $study->id, 404);

        $disk = Storage::disk($studyImage->disk ?: config('filesystems.uploads_disk', 'local'));

        // Borrar la carpeta del estudio (ZIP + PNGs) si existe; el enlace PACS no tiene archivos.
        if ($studyImage->zip_path) {
            $base = dirname((string) $studyImage->zip_path);
            try {
                $disk->deleteDirectory($base);
            } catch (\Throwable $e) {
                // No bloquear el borrado del registro si el storage falla.
            }
        }

        // Borrar también los análisis IA (MedGemma) asociados a esta imagen.
        \App\Models\StudyAiAnalysis::where('study_image_id', $studyImage->id)->delete();

        $studyImage->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * Las escrituras sobre las imágenes de un estudio (subir DICOM, ligar el UID del PACS, enlace externo,
     * cortes para la IA) solo en un estudio que el usuario atiende: la regla de la bandeja de Procedimientos
     * (StudyAccess). Leer sigue con ImagingScope (index, serveImage).
     */
    private function assertAttends(Request $request, Study $study): void
    {
        abort_unless(StudyAccess::canAttend($request->user(), $study), 403, 'Este estudio no está a su cargo.');
    }

    private function present(StudyImage $img): array
    {
        return [
            'id' => $img->id,
            'modality' => $img->modality,
            'image_count' => $img->image_count,
            'pacs_url' => $img->pacs_url,
            'original_name' => $img->original_name,
            'created_at' => optional($img->created_at)->toIso8601String(),
            'urls' => $img->pngUrls(),
        ];
    }
}
