<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\PacsStudy;
use App\Models\Study;
use App\Support\ImagingScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Segunda matriz, renglones 11 y 23: vista previa de las imágenes desde la lista de estudios. Por cada estudio
 * del PACS ligado al de la app, su miniatura (la de PacsImagingController::thumbnail) y sus datos: fecha,
 * modalidades, descripción, series e imágenes; más los enlaces al visor y al expediente radiológico para comparar
 * estudios del mismo paciente. Mismo permiso y alcance por sede que «Ver imágenes» (`ver-imagenes`, ImagingScope).
 */
class PacsPreviewController extends Controller
{
    /** GET /imagenes/estudios/{study}/vista-previa */
    public function show(Request $request, Study $study): JsonResponse
    {
        abort_unless(ImagingScope::allowsStudy($request->user(), $study), 404);
        // Ligados por el emparejador o vinculados a mano (`studies.pacs_study_uid`): todos sus UID.
        $uids = $study->pacsUids();
        $entries = PacsStudy::query()->whereIn('study_instance_uid', $uids)->orderBy('study_date')->get()
            ->filter(fn (PacsStudy $p) => ImagingScope::allowsUid($request->user(), $p->study_instance_uid))
            ->map(fn (PacsStudy $p) => [
                'uid' => $p->study_instance_uid,
                'date' => $p->study_date ? (is_string($p->study_date) ? $p->study_date : $p->study_date->format('Y-m-d')) : null,
                'description' => $p->description,
                'modalities' => array_values(array_diff($p->modalityList(), ['SR', 'PR', 'KO'])),
                'series' => (int) $p->series_count,
                'images' => (int) $p->instances_count,
                'thumb_url' => route('imagenes.miniatura', $p),
            ])->values();
        $patientCount = PacsStudy::uidsForPatient($study->patient_id)->count();

        return response()->json([
            'study_id' => $study->id,
            'entries' => $entries,
            'linked_uids' => count($uids),
            'viewer_url' => $uids ? route('imagenes.ver', $study) : null,
            'patient_pacs_count' => $patientCount,
            'expediente_url' => $patientCount > 1 ? route('imagenes.expediente', ['patient' => $study->patient_id, 'estudio' => $study->id]) : null,
        ], 200, ['Cache-Control' => 'no-store']);
    }
}
