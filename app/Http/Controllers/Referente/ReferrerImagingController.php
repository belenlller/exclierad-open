<?php

namespace App\Http\Controllers\Referente;

use App\Domain\Pacs\OrthancClient;
use App\Enums\StudyStatus;
use App\Http\Controllers\Controller;
use App\Models\Interpretation;
use App\Models\PacsStudy;
use App\Models\Patient;
use App\Models\Study;
use App\Models\User;
use App\Support\ReferrerImaging;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Throwable;

/**
 * Imágenes del PACS para el médico referente (numerales 14 y 66): «Ver imágenes» de un estudio que él
 * envió, su expediente radiológico (solo sus estudios de ese paciente, con el informe aprobado) y las
 * miniaturas. Rutas propias bajo `/referente/imagenes`, con el permiso propio `ver-imagenes-referente`;
 * las del personal (`/imagenes`, `ver-imagenes`) no cambian. El visor es el mismo OHIF, que lee por el
 * proxy DICOMweb, donde DicomWebController vuelve a validar cada UID con ReferrerImaging.
 * Todo lo que no es suyo da 403 y cada consulta queda en la bitácora.
 */
class ReferrerImagingController extends Controller
{
    /** Igual que el expediente del personal: más de esto ya no es comparar. */
    private const MAX_COMPARE = 4;

    /** GET /referente/imagenes/estudios/{study}: lo que la pantalla necesita para pintar los botones. */
    public function info(Request $request, Study $study): JsonResponse
    {
        $user = $this->authorizeStudy($request, $study);
        $uids = $study->pacsUids();
        $patientUids = $this->patientUids($user, $study->patient_id);

        return response()->json([
            'study_id' => $study->id,
            'uids' => $uids,
            'matched_by_name' => $study->pacsStudies()->get(['pacs_studies.id'])
                ->contains(fn ($p) => str_starts_with((string) $p->pivot->matched_by, 'name')),
            'viewer_url' => $uids ? route('referente.imagenes.ver', $study) : null,
            'patient_pacs_count' => count($patientUids),
            'expediente_url' => count($patientUids) > 1
                ? route('referente.imagenes.expediente', ['patient' => $study->patient_id, 'estudio' => $study->id])
                : null,
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /** GET /referente/imagenes/estudios/{study}/ver: abre el visor con los UID de ese estudio. */
    public function open(Request $request, Study $study): RedirectResponse
    {
        $user = $this->authorizeStudy($request, $study);
        $uids = $study->pacsUids();
        abort_if($uids === [], 404, 'Este estudio no tiene imágenes en el PACS.');

        ReferrerImaging::record($request, $user, ReferrerImaging::ACTION_VIEW, $study->patient_id, $study->id,
            'Apertura del visor por el médico referente', ['uids' => $uids]);

        return redirect()->to($this->viewerUrl($uids));
    }

    /** GET /referente/imagenes/expediente/{patient}: los estudios de ese paciente que él envió. */
    public function expediente(Request $request, int $patient): InertiaResponse
    {
        $user = $request->user();
        $studies = $this->studiesWithImages($user, $patient);
        // Sin un estudio suyo de ese paciente no se revela ni el nombre: 403 parejo.
        if ($studies->isEmpty()) {
            $this->deny($request, $user, null, ['patient_id' => $patient, 'via' => 'expediente']);
        }
        $model = Patient::findOrFail($patient, ['id', 'first_name', 'paternal_last_name', 'maternal_last_name', 'birth_date', 'gender']);

        ReferrerImaging::record($request, $user, ReferrerImaging::ACTION_EXPEDIENTE, $model->id,
            $request->integer('estudio') ?: null, 'Consulta del expediente radiológico por el médico referente',
            ['study_ids' => $studies->pluck('id')->all()]);

        return Inertia::render('PacsExpediente', [
            'patient' => [
                'id' => $model->id,
                'full_name' => $model->full_name,
                'birth_date' => $model->birth_date?->toDateString(),
                'age' => $model->age,
                'gender' => $model->gender,
            ],
            'entries' => $this->entries($studies),
            'highlightStudyId' => $request->integer('estudio') ?: null,
            'maxCompare' => self::MAX_COMPARE,
            'canReview' => false,
            // El comparativo del referente pasa por su propia ruta (y su propia validación).
            'compareBase' => '/referente/imagenes/expediente/'.$model->id.'/abrir',
            'backUrl' => route('procedures.index'),
        ]);
    }

    /** GET /referente/imagenes/expediente/{patient}/abrir?uids=a,b: comparativo, solo con UID suyos. */
    public function compare(Request $request, int $patient): RedirectResponse
    {
        $user = $request->user();
        $wanted = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $request->query('uids'))))));
        abort_if($wanted === [] || count($wanted) > self::MAX_COMPARE, 422, 'Elige de 1 a '.self::MAX_COMPARE.' estudios.');
        $mine = $this->patientUids($user, $patient);
        if (array_diff($wanted, $mine) !== []) {
            $this->deny($request, $user, null, ['patient_id' => $patient, 'via' => 'comparativo', 'uids' => $wanted]);
        }

        ReferrerImaging::record($request, $user, ReferrerImaging::ACTION_VIEW, $patient, null,
            'Apertura del visor por el médico referente', ['uids' => $wanted, 'comparativo' => count($wanted) > 1]);

        return redirect()->to($this->viewerUrl($wanted));
    }

    /** GET /referente/imagenes/miniatura/{pacsStudy}: JPEG pequeño de un estudio suyo. */
    public function thumbnail(Request $request, PacsStudy $pacsStudy, OrthancClient $orthanc): Response
    {
        abort_unless($orthanc->configured(), 404);
        if (! ReferrerImaging::allowsUid($request->user(), $pacsStudy->study_instance_uid)) {
            $this->deny($request, $request->user(), null, ['via' => 'miniatura', 'pacs_study_id' => $pacsStudy->id]);
        }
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

    /** El estudio debe ser suyo; si no, 403 y queda anotado el intento. */
    private function authorizeStudy(Request $request, Study $study): User
    {
        $user = $request->user();
        if (! ReferrerImaging::allowsStudy($user, $study)) {
            $this->deny($request, $user, $study, ['via' => 'estudio']);
        }

        return $user;
    }

    private function deny(Request $request, User $user, ?Study $study, array $extra): never
    {
        ReferrerImaging::record($request, $user, ReferrerImaging::ACTION_DENIED, null, $study?->id,
            'Intento de abrir imágenes de un estudio que no envió', $extra);
        abort(403, 'Solo se ven las imágenes de los estudios que usted envió.');
    }

    /** @return \Illuminate\Support\Collection<int, Study> */
    private function studiesWithImages(User $user, int $patientId)
    {
        return ReferrerImaging::studiesOfPatient($user, $patientId)
            ->where('status', '!=', StudyStatus::CANCELADO->value)
            ->where(fn ($q) => $q->whereNotNull('pacs_study_uid')->orWhereHas('pacsLinks'))
            ->with(['studyTypes:id,name', 'pacsStudies'])
            ->get(['id', 'patient_id', 'branch_id', 'study_date', 'status', 'pacs_study_uid', 'doctor_id']);
    }

    /** @return list<string> los StudyInstanceUID de los estudios suyos de ese paciente. */
    private function patientUids(User $user, int $patientId): array
    {
        return $this->studiesWithImages($user, $patientId)
            ->flatMap(fn (Study $s) => $s->pacsUids())->unique()->values()->all();
    }

    /**
     * Tarjetas del expediente: una por StudyInstanceUID, la más reciente primero. Cada estudio lleva el
     * enlace a su informe solo si tiene uno aprobado vigente (los borradores no se ofrecen ni se sirven).
     */
    private function entries($studies): array
    {
        $approved = Interpretation::query()->whereIn('study_id', $studies->pluck('id'))
            ->where('is_current', true)->where('status', StudyStatus::APROBADO->value)
            ->distinct()->pluck('study_id')->map(fn ($id) => (int) $id)->all();

        $byUid = [];
        foreach ($studies as $study) {
            $appStudy = [
                'id' => $study->id,
                'date' => $study->study_date?->toDateString(),
                'types' => $study->studyTypes->pluck('name')->implode(', '),
                'status' => $study->status instanceof StudyStatus ? $study->status->label() : (string) $study->status,
                'report_url' => in_array($study->id, $approved, true) ? route('studies.interpretations.pdf', $study->id) : null,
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
                    'thumb_url' => route('referente.imagenes.miniatura', $p),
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
}
