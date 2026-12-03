<?php

namespace App\Http\Controllers\Informes;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ReportImage;
use App\Models\Study;
use App\Models\StudyImage;
use App\Support\Informes\ReportImages;
use App\Support\Informes\StudyScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Imágenes clave del editor del informe (matriz 2, renglón 60). Listar, subir y tomar un cuadro del
 * estudio piden `escribir-interpretacion` (ruta) y que el usuario vea el estudio (StudyScope); ver una
 * imagen pide `consultar-interpretaciones` y ver su estudio. Cada alta queda en la bitácora.
 */
class ReportImageController extends Controller
{
    private const MAX_CAPTURES = 48;

    public function index(Request $request, Study $study): JsonResponse
    {
        abort_unless(StudyScope::allows($request->user(), $study), 404);

        $uploaded = ReportImage::where('study_id', $study->id)->orderByDesc('id')->limit(60)->get()
            ->map->toEditor()->values();
        $captures = [];
        foreach (StudyImage::where('study_id', $study->id)->where('status', 'ready')->orderBy('id')->get() as $si) {
            foreach (array_keys($si->png_paths ?? []) as $idx) {
                if (count($captures) >= self::MAX_CAPTURES) {
                    break 2;
                }
                $captures[] = [
                    'preview' => route('studies.dicom-image', ['studyImage' => $si->id, 'idx' => $idx]),
                    'ref' => ['study_image_id' => $si->id, 'idx' => $idx],
                ];
            }
        }

        return response()->json(['uploaded' => $uploaded, 'captures' => $captures]);
    }

    public function store(Request $request, Study $study): JsonResponse
    {
        abort_unless(StudyScope::allows($request->user(), $study), 404);
        $request->validate(
            ['image' => 'required|file|mimes:png,jpg,jpeg|max:10240'],
            ['image.mimes' => 'Solo imágenes PNG o JPEG.', 'image.max' => 'La imagen pasa de 10 MB.'],
        );
        // Reserva de disco y, en el demo público, tope diario de las cuentas demo (UploadQuota).
        \App\Support\UploadQuota::consume($request->user(), \App\Support\UploadQuota::ARCHIVOS, (int) $request->file('image')->getSize());
        $image = ReportImages::fromUpload($study, $request->user(), $request->file('image'));
        $this->audit($request, $study, $image);

        return response()->json($image->toEditor(), 201);
    }

    /** Copia un cuadro del estudio cargado (PNG derivado del DICOM) como imagen del informe. */
    public function fromCapture(Request $request, Study $study): JsonResponse
    {
        abort_unless(StudyScope::allows($request->user(), $study), 404);
        $data = $request->validate(['study_image_id' => 'required|integer', 'idx' => 'required|integer|min:0']);
        $si = StudyImage::where('study_id', $study->id)->findOrFail($data['study_image_id']);
        $path = ($si->png_paths ?? [])[$data['idx']] ?? null;
        abort_unless($path && Storage::disk($si->disk)->exists($path), 404);

        $bytes = Storage::disk($si->disk)->get($path);
        \App\Support\UploadQuota::consume($request->user(), \App\Support\UploadQuota::ARCHIVOS, strlen((string) $bytes));
        $image = ReportImages::store($study, $request->user(), $bytes, 'cuadro', 'Cuadro '.($data['idx'] + 1));
        $this->audit($request, $study, $image);

        return response()->json($image->toEditor(), 201);
    }

    public function show(Request $request, ReportImage $image)
    {
        abort_unless($image->study && StudyScope::allows($request->user(), $image->study), 404);
        $bytes = $image->contents();
        abort_if($bytes === null, 404);

        return response($bytes, 200, [
            'Content-Type' => $image->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
            'Content-Disposition' => 'inline',
        ]);
    }

    private function audit(Request $request, Study $study, ReportImage $image): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => 'REPORT_IMAGE_ADDED',
            'patient_id' => $study->patient_id, 'study_id' => $study->id,
            'model_type' => ReportImage::class, 'model_id' => $image->id,
            'new_values' => ['source' => $image->source, 'sha256' => $image->sha256, 'bytes' => $image->size_bytes],
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);
    }
}
