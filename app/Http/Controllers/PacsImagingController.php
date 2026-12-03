<?php

namespace App\Http\Controllers;

use App\Domain\Pacs\OrthancClient;
use App\Enums\StudyStatus;
use App\Models\AuditLog;
use App\Models\PacsStudy;
use App\Models\Patient;
use App\Models\Study;
use App\Support\ImagingScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Throwable;

/**
 * Imágenes del PACS para el personal (sistema.<dominio>): «Ver imágenes» de un estudio, expediente
 * radiológico del paciente con miniaturas y comparativos, y las miniaturas mismas. El visor es el OHIF de
 * la app (`/ohif`), que lee por el proxy DICOMweb con las credenciales de Orthanc del lado del servidor.
 * Cada apertura queda en `audit_log`. Permiso: `ver-imagenes`, y por sede (ImagingScope): los médicos,
 * Admin y Dirección ven todas; los demás puestos, solo las imágenes de su sede.
 */
class PacsImagingController extends Controller
{
    /** Más estudios que esto en un solo visor ya no es comparar. */
    private const MAX_COMPARE = 4;

    /** GET /imagenes/estudios/{study}: lo que la pantalla necesita para pintar los botones. */
    public function info(Request $request, Study $study): JsonResponse
    {
        abort_unless(ImagingScope::allowsStudy($request->user(), $study), 404);
        $uids = $study->pacsUids();
        $links = $study->pacsStudies()->get(['pacs_studies.id', 'pacs_studies.match_note']);
        $patientCount = PacsStudy::uidsForPatient($study->patient_id)->count();

        return response()->json([
            'study_id' => $study->id,
            'uids' => $uids,
            // ¿Alguna liga salió por nombre (el número del DICOM no coincidía)? La pantalla lo advierte.
            'matched_by_name' => $links->contains(fn ($p) => str_starts_with((string) $p->pivot->matched_by, 'name')),
            'notes' => $links->pluck('match_note')->filter()->unique()->values(),
            'viewer_url' => $uids ? route('imagenes.ver', $study) : null,
            'patient_pacs_count' => $patientCount,
            'expediente_url' => $patientCount > 1 ? route('imagenes.expediente', ['patient' => $study->patient_id, 'estudio' => $study->id]) : null,
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /** GET /imagenes/estudios/{study}/ver: abre el visor con todos los StudyInstanceUID del estudio. */
    public function open(Request $request, Study $study): RedirectResponse
    {
        abort_unless(ImagingScope::allowsStudy($request->user(), $study), 404);
        $uids = $study->pacsUids();
        abort_if($uids === [], 404, 'Este estudio no tiene imágenes en el PACS.');

        $this->audit($request, 'STAFF_IMAGES_VIEW', $study->patient_id, $study->id, ['uids' => count($uids)]);
        ImagingScope::recordIfOtherBranch($request, $request->user(), $uids, $study->patient_id, $study->id);

        return redirect()->to($this->viewerUrl($uids));
    }

    /** GET /imagenes/expediente/{patient}: todos los estudios del paciente en el PACS. */
    public function expediente(Request $request, int $patient): InertiaResponse|RedirectResponse
    {
        $current = Patient::currentIdFor($patient);
        if ($current !== $patient && Patient::whereKey($patient)->exists()) {
            return redirect()->route('imagenes.expediente', ['patient' => $current] + $request->only('estudio'));
        }
        $model = Patient::findOrFail($patient, ['id', 'first_name', 'paternal_last_name', 'maternal_last_name', 'birth_date', 'gender']);

        $this->audit($request, 'PACS_EXPEDIENTE_VIEW', $model->id, $request->integer('estudio') ?: null, []);
        \App\Support\CrossBranchAccess::record($request, $request->user(), $model->id, 'expediente_radiologico');

        return Inertia::render('PacsExpediente', [
            'patient' => [
                'id' => $model->id,
                'full_name' => $model->full_name,
                'birth_date' => $model->birth_date?->toDateString(),
                'age' => $model->age,
                'gender' => $model->gender,
            ],
            'entries' => $this->entries($model->id, $request->user()),
            'highlightStudyId' => $request->integer('estudio') ?: null,
            'maxCompare' => self::MAX_COMPARE,
            'canReview' => \App\Support\ViewAccess::allows($request->user(), 'menu.pacs'),
            // Medios (cédula 47-53, 5 y 52): grabar disco y enviar objetos al PACS desde esta pantalla.
            'maxDisc' => (int) config('medios.disc.max_studies', 10),
            'pacsWritable' => app(\App\Domain\Media\PacsStoreClient::class)->configured(),
        ]);
    }

    /** GET /imagenes/expediente/{patient}/abrir?uids=a,b: comparativo de estudios DEL MISMO paciente. */
    public function compare(Request $request, int $patient): RedirectResponse
    {
        $wanted = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $request->query('uids'))))));
        $allowed = PacsStudy::uidsForPatient($patient)->all();
        abort_if($wanted === [] || count($wanted) > self::MAX_COMPARE, 422, 'Elige de 1 a '.self::MAX_COMPARE.' estudios.');
        abort_if(array_diff($wanted, $allowed) !== [], 403, 'Solo se comparan estudios de este paciente.');
        foreach ($wanted as $uid) {
            abort_unless(ImagingScope::allowsUid($request->user(), $uid), 403, 'Solo se ven las imágenes de tu sede.');
        }

        $this->audit($request, 'STAFF_IMAGES_VIEW', $patient, null, ['uids' => count($wanted), 'comparativo' => count($wanted) > 1]);
        ImagingScope::recordIfOtherBranch($request, $request->user(), $wanted, $patient);

        return redirect()->to($this->viewerUrl($wanted));
    }

    /** GET /imagenes/miniatura/{pacsStudy}: JPEG pequeño (Orthanc lo reescala), en caché un día. */
    public function thumbnail(Request $request, PacsStudy $pacsStudy, OrthancClient $orthanc): Response
    {
        abort_unless($orthanc->configured(), 404);
        abort_unless(ImagingScope::allowsUid($request->user(), $pacsStudy->study_instance_uid), 404);
        $key = 'pacs-thumb:'.$pacsStudy->orthanc_id.':'.$pacsStudy->instances_count;
        $b64 = Cache::get($key);
        if ($b64 === null) {
            try {
                $jpeg = $orthanc->thumbnail($pacsStudy->orthanc_id);
            } catch (Throwable) {
                $jpeg = null;
            }
            abort_if($jpeg === null, 404);
            $b64 = base64_encode($jpeg);
            Cache::put($key, $b64, now()->addDay());
        }

        return response(base64_decode($b64), 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=3600',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /**
     * Tarjetas del expediente radiológico: una por StudyInstanceUID del paciente, la más reciente primero.
     * Incluye los UID vinculados a mano que no están en el índice del PACS (sin miniatura).
     */
    private function entries(int $patientId, \App\Models\User $user): array
    {
        $studies = Study::query()->where('patient_id', $patientId)
            // Por sede: quien no ve todas solo ve las imágenes de los estudios de su unidad.
            ->when(! ImagingScope::seesAll($user), fn ($q) => $q->where('branch_id', $user->branch_id ?? -1))
            ->where(fn ($q) => $q->whereNotNull('pacs_study_uid')->orWhereHas('pacsLinks'))
            ->with(['studyTypes:id,name', 'pacsStudies'])
            ->get(['id', 'patient_id', 'branch_id', 'study_date', 'status', 'pacs_study_uid']);

        $byUid = [];
        foreach ($studies as $study) {
            $appStudy = [
                'id' => $study->id,
                'date' => $study->study_date?->toDateString(),
                'types' => $study->studyTypes->pluck('name')->implode(', '),
                'status' => $study->status instanceof StudyStatus ? $study->status->label() : (string) $study->status,
            ];
            foreach ($study->pacsStudies as $p) {
                $byUid[$p->study_instance_uid] ??= [
                    'uid' => $p->study_instance_uid,
                    'pacs_id' => $p->id,
                    'date' => $p->study_date?->toDateString(),
                    'description' => $p->description,
                    'modalities' => collect($p->modalityList())->reject(fn ($m) => in_array($m, ['SR', 'PR', 'KO'], true))->values(),
                    'series' => (int) $p->series_count,
                    'instances' => (int) $p->instances_count,
                    'matched_by' => $p->pivot->matched_by,
                    'confirmed' => $p->pivot->status === 'confirmed',
                    'thumb_url' => route('imagenes.miniatura', $p),
                    'studies' => [],
                ];
                $byUid[$p->study_instance_uid]['studies'][] = $appStudy;
            }
            if ($study->pacs_study_uid && ! isset($byUid[$study->pacs_study_uid])) {
                $byUid[$study->pacs_study_uid] = [
                    'uid' => $study->pacs_study_uid, 'pacs_id' => null, 'date' => $appStudy['date'], 'description' => null,
                    'modalities' => [], 'series' => 0, 'instances' => 0, 'matched_by' => 'manual', 'confirmed' => true,
                    'thumb_url' => null, 'studies' => [$appStudy],
                ];
            } elseif ($study->pacs_study_uid && ! in_array($study->id, array_column($byUid[$study->pacs_study_uid]['studies'], 'id'), true)) {
                $byUid[$study->pacs_study_uid]['studies'][] = $appStudy;
            }
        }

        return collect($byUid)->sortByDesc(fn ($e) => ($e['date'] ?? '').'|'.$e['uid'])->values()->all();
    }

    /** @param  list<string>  $uids */
    private function viewerUrl(array $uids): string
    {
        return '/ohif/viewer?StudyInstanceUIDs='.rawurlencode(implode(',', $uids));
    }

    private function audit(Request $request, string $action, ?int $patientId, ?int $studyId, array $extra): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'description' => $action === 'PACS_EXPEDIENTE_VIEW' ? 'Consulta del expediente radiológico' : 'Apertura del visor de imágenes',
            'patient_id' => $patientId,
            'study_id' => $studyId,
            'new_values' => $extra ?: null,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
