<?php

namespace App\Http\Controllers;

use App\Domain\Illustration\Exceptions\IllustrationException;
use App\Domain\Illustration\IllustrationStage;
use App\Domain\Illustration\MammographyFinding;
use App\Domain\Illustration\Services\IllustrationImaging;
use App\Domain\Illustration\Services\IllustrationService;
use App\Domain\Illustration\Services\MammographySources;
use App\Models\ConsentForm;
use App\Models\Study;
use App\Models\StudyIllustration;
use App\Support\DemoLegend;
use App\Support\PublicDemo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Pestaña «Ilustración para paciente» del estudio (Procedimientos).
 *
 * Reglas que este controlador hace cumplir (además de bandera, Gate y vista en la ruta):
 *  - Alcance por estudio con StudyIllustrationPolicy (radiólogo asignado + unidad): sin eso, 403.
 *  - Solo estudios con servicio de mastografía, con llave y modelo configurados: si no, 422 con el
 *    motivo, y no se llama a nadie.
 *  - Sin consentimiento `ilustracion_mastografia` firmado: 422 y no se llama al modelo.
 *  - La vista de origen solo se acepta si pertenece a ESTE estudio (lista calculada en el servidor).
 *  - Solo se sirve la imagen ROTULADA. La cruda y el recorte de entrada no tienen ruta.
 *  - No hay ruta de borrado: descartar es un cambio de estado y una aprobada no se descarta.
 */
class StudyIllustrationController extends Controller
{
    public function __construct(
        private readonly IllustrationService $illustrations,
        private readonly MammographySources $sources,
    ) {}

    /** Tope de ilustraciones no aprobadas que se listan (las aprobadas van siempre: son constancia). */
    private const LIST_LIMIT = 60;

    /** Estado de la pestaña: disponibilidad, consentimiento, vistas, catálogo e ilustraciones. */
    public function index(Study $study): JsonResponse
    {
        $this->authorizeStudy($study);

        // Etapas cuya petición murió: se cierran como error antes de enseñarlas (sin cron).
        $this->illustrations->expireStale($study);

        $consent = $this->illustrations->latestConsent($study);
        $availability = $this->illustrations->availability($study);
        $sources = $this->illustrations->isMammography($study) ? $this->sources->list($study) : ['views' => [], 'pacs_error' => null];

        return response()->json([
            'availability' => $availability,
            'consent' => $consent ? [
                'id' => $consent->id,
                'signed' => (bool) $consent->signed_at,
                'signed_at' => optional($consent->signed_at)->toIso8601String(),
                'witness' => $consent->witness,
                'content' => $consent->content,
            ] : null,
            'views' => array_map(fn ($v) => [
                'key' => $v['key'],
                'label' => $v['label'],
                'preview_url' => route('illustrations.source', ['study' => $study->id, 'key' => $v['key']]),
            ], $sources['views']),
            'pacs_error' => $sources['pacs_error'],
            'pacs_linked' => (bool) $study->pacs_study_uid,
            'findings' => MammographyFinding::catalog(),
            // Créditos de las imágenes de demostración (la ilustración adapta material CC BY de CMMD): la página
            // ya existe en esta rama y solo responde en el demo público o en la red de demostración.
            'credits_url' => (PublicDemo::enabled() || DemoLegend::enabled())
                ? route('demo.credits', [], false) : null,
            'max_stages' => IllustrationService::MAX_STAGES,
            'processing_timeout' => $this->illustrations->processingTimeout(),
            // Lo descartado no se lista; lo listo de lotes anteriores SÍ, agrupado por lote en la pantalla,
            // hasta que el médico lo descarte. Las aprobadas van todas, aunque pasen del tope.
            'illustrations' => $this->listed($study),
        ]);
    }

    private function listed(Study $study)
    {
        $with = ['approver:id,name', 'creator:id,name'];
        $approved = StudyIllustration::where('study_id', $study->id)
            ->where('status', StudyIllustration::STATUS_APPROVED)
            ->with($with)->get();
        $others = StudyIllustration::where('study_id', $study->id)
            ->whereNotIn('status', [StudyIllustration::STATUS_APPROVED, StudyIllustration::STATUS_DISCARDED])
            ->with($with)->orderByDesc('id')->limit(self::LIST_LIMIT)->get();

        return $approved->concat($others)->sortByDesc('id')
            ->map(fn (StudyIllustration $i) => $this->present($i))->values();
    }

    /** Vista de origen para marcar la zona (JPEG reducido). Misma validación de pertenencia. */
    public function source(Request $request, Study $study)
    {
        $this->authorizeStudy($study);
        abort_unless($this->illustrations->isMammography($study), 404);

        $key = $request->query('key');
        $view = is_string($key) ? $this->sources->find($study, $key) : null;
        abort_unless($view !== null, 404);

        try {
            $imaging = app(IllustrationImaging::class);
            $binary = $imaging->jpeg($imaging->loadWorking($this->sources->fetch($study, $view), 1400), 88);
        } catch (IllustrationException) {
            abort(404, 'No se pudo obtener la imagen de esa vista.');
        }

        return $this->privateImage($binary);
    }

    /** Prepara el consentimiento desde la plantilla en esta misma pestaña (o devuelve el existente). */
    public function prepareConsent(Study $study): JsonResponse
    {
        $this->authorizeStudy($study);
        if (! $this->illustrations->isMammography($study)) {
            return response()->json(['message' => 'Este estudio no tiene un servicio de mastografía (MG).'], 422);
        }

        $consent = $this->illustrations->prepareConsent($study);

        return response()->json([
            'id' => $consent->id,
            'signed' => (bool) $consent->signed_at,
            'content' => $consent->content,
        ]);
    }

    /** Marca firmado el consentimiento de ilustración de ESTE estudio (firma en papel recabada). */
    public function signConsent(Request $request, Study $study, ConsentForm $consent): JsonResponse
    {
        $this->authorizeStudy($study);
        abort_unless((int) $consent->study_id === (int) $study->id && $consent->type === IllustrationService::CONSENT_TYPE, 404);

        $data = $request->validate(['witness' => ['nullable', 'string', 'max:255']]);

        try {
            $consent = $this->illustrations->signConsent($study, $consent, $data['witness'] ?? null);
        } catch (IllustrationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'id' => $consent->id,
            'signed' => true,
            'signed_at' => optional($consent->signed_at)->toIso8601String(),
        ]);
    }

    /**
     * Genera UNA etapa. La pantalla manda las etapas elegidas una por una con el mismo `batch_uid`
     * (lo devuelve la primera): tres etapas con reintento no caben en el tiempo de una petición.
     */
    public function store(Request $request, Study $study): JsonResponse
    {
        $this->authorizeStudy($study);

        $data = $request->validate([
            'source_key' => ['required', 'string', 'max:300'],
            'finding' => ['required', Rule::enum(MammographyFinding::class)],
            'stage' => ['required', Rule::enum(IllustrationStage::class)],
            'region' => ['required', 'array'],
            'region.cx' => ['required', 'numeric', 'min:0', 'max:1'],
            'region.cy' => ['required', 'numeric', 'min:0', 'max:1'],
            'region.radius' => ['required', 'numeric', 'min:0.02', 'max:0.25'],
            'notes' => ['nullable', 'string', 'max:500'],
            'batch_uid' => ['nullable', 'uuid'],
            // Reintento de una etapa cuya petición falló y que se quedó «en proceso» (folio de esa fila).
            'replace_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $availability = $this->illustrations->availability($study);
        if (! $availability['available']) {
            return response()->json(['message' => $availability['reason']], 422);
        }

        // Candado duro: sin el consentimiento firmado de ESTE estudio no se llama al modelo.
        $consent = $this->illustrations->signedConsent($study);
        if (! $consent) {
            return response()->json([
                'message' => 'Falta el consentimiento firmado de la paciente para la ilustración. Prepárelo y márquelo firmado en esta misma pestaña.',
            ], 422);
        }

        $view = $this->sources->find($study, $data['source_key']);
        if (! $view) {
            return response()->json(['message' => 'La vista elegida no pertenece a este estudio o ya no está disponible.'], 422);
        }

        $finding = MammographyFinding::from($data['finding']);
        $stage = IllustrationStage::from($data['stage']);
        $region = IllustrationImaging::clampRegion($data['region']);

        // Una etapa que se quedó «en proceso» porque murió su petición ya no ocupa su lugar en el lote.
        $this->illustrations->expireStale($study);

        // Lote: el primero lo abre; los siguientes deben ser la misma zona, vista y hallazgo. Abrir un
        // lote nuevo NO toca los anteriores: lo listo sigue a la vista hasta que el médico lo descarte.
        $batch = $data['batch_uid'] ?? null;
        $replaceId = $data['replace_id'] ?? null;
        if ($batch === null) {
            if ($replaceId !== null) {
                return response()->json(['message' => 'Para reintentar una etapa indique su lote.'], 422);
            }
            $batch = (string) Str::uuid();
        } else {
            $rows = StudyIllustration::where('study_id', $study->id)->where('batch_uid', $batch)->get();
            $first = $rows->sortBy('id')->first();
            if (! $first) {
                return response()->json(['message' => 'Ese lote no existe en este estudio.'], 422);
            }
            if ($first->finding_key !== $finding->value || ($first->source['key'] ?? null) !== $view['key'] || $first->region != $region) {
                return response()->json(['message' => 'Todas las etapas de un lote son de la misma zona, vista y tipo de hallazgo. Genere un lote nuevo.'], 422);
            }

            // Reintento: la etapa que falló debe ser de ESTE lote y de ESTA etapa. Si sigue «en proceso»
            // se da por interrumpida; si ya es error o rechazo, no ocupa lugar y no hay nada que cerrar.
            if ($replaceId !== null) {
                $stuck = $rows->firstWhere('id', (int) $replaceId);
                if (! $stuck || $stuck->stage_key !== $stage->value) {
                    return response()->json(['message' => 'La etapa a reintentar no es de este lote.'], 422);
                }
                if ($stuck->status === StudyIllustration::STATUS_PROCESSING) {
                    $this->illustrations->interruptForRetry($stuck);
                    $rows = StudyIllustration::where('study_id', $study->id)->where('batch_uid', $batch)->get();
                }
            }

            $vivas = $rows->whereIn('status', [StudyIllustration::STATUS_PROCESSING, StudyIllustration::STATUS_READY, StudyIllustration::STATUS_APPROVED]);
            if ($vivas->contains('stage_key', $stage->value)) {
                return response()->json(['message' => 'Esa etapa ya está en el lote.'], 422);
            }
            if ($vivas->count() >= IllustrationService::MAX_STAGES) {
                return response()->json(['message' => 'Un lote lleva hasta '.IllustrationService::MAX_STAGES.' etapas.'], 422);
            }
            if ($rows->count() >= IllustrationService::MAX_ROWS_PER_BATCH) {
                return response()->json(['message' => 'Este lote llegó al tope de '.IllustrationService::MAX_ROWS_PER_BATCH.' intentos. Genere un lote nuevo.'], 422);
            }
        }

        // Una etapa son hasta dos llamadas al modelo de ~15 s cada una, más la vista del PACS.
        @set_time_limit(180);

        $ill = $this->illustrations->generate(
            $study, $view, $finding, $stage, $region, $data['notes'] ?? null, $batch, $consent,
        );

        return response()->json(['illustration' => $this->present($ill), 'batch_uid' => $batch]);
    }

    public function approve(Request $request, Study $study, StudyIllustration $studyIllustration): JsonResponse
    {
        abort_unless((int) $studyIllustration->study_id === (int) $study->id, 404);
        Gate::authorize('approve', $studyIllustration);

        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        try {
            $ill = $this->illustrations->approve($studyIllustration, $data['note'] ?? null);
        } catch (IllustrationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['illustration' => $this->present($ill)]);
    }

    public function discard(Study $study, StudyIllustration $studyIllustration): JsonResponse
    {
        abort_unless((int) $studyIllustration->study_id === (int) $study->id, 404);
        Gate::authorize('discard', $studyIllustration);

        try {
            $ill = $this->illustrations->discard($studyIllustration);
        } catch (IllustrationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['illustration' => $this->present($ill)]);
    }

    /** Sirve SOLO la imagen rotulada, y solo si está lista o aprobada. La cruda no tiene ruta. */
    public function image(StudyIllustration $studyIllustration)
    {
        Gate::authorize('view', $studyIllustration);
        abort_unless($studyIllustration->isServable(), 404);

        $disk = Storage::disk((string) $studyIllustration->disk);
        abort_unless($disk->exists((string) $studyIllustration->stamped_path), 404);

        return $this->privateImage($disk->get((string) $studyIllustration->stamped_path));
    }

    private function authorizeStudy(Study $study): void
    {
        Gate::authorize('illustrate', [StudyIllustration::class, $study]);
    }

    private function privateImage(string $binary)
    {
        return response($binary, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline',
            // No se cachea ni se indexa: esto no circula.
            'Cache-Control' => 'no-store, private, max-age=0',
            'Pragma' => 'no-cache',
            'X-Robots-Tag' => 'noindex, noimageindex',
        ]);
    }

    private function present(StudyIllustration $i): array
    {
        $finding = MammographyFinding::tryFrom($i->finding_key);
        $stage = IllustrationStage::tryFrom($i->stage_key);

        return [
            'id' => $i->id,
            'batch_uid' => $i->batch_uid,
            'stage_no' => $i->stage_no,
            'finding_key' => $i->finding_key,
            'finding_label' => $i->finding_label,
            'stage_key' => $i->stage_key,
            'stage_label' => $i->stage_label,
            'typical' => $finding && $stage ? $finding->typicalDescription($stage) : null,
            'source_key' => $i->source['key'] ?? null,
            'source_label' => $i->source_label,
            'region' => $i->region,
            'notes' => $i->notes,
            'status' => $i->status,
            'refusal_reason' => $i->refusal_reason,
            'error_message' => $i->error_message,
            'attempts' => $i->attempts,
            'drift_scores' => $i->drift_scores,
            'drift_threshold' => $i->drift_threshold !== null ? (float) $i->drift_threshold : null,
            'url' => $i->url(),
            'created_by_name' => $i->creator?->name,
            'created_at' => optional($i->created_at)->toIso8601String(),
            'approved_at' => optional($i->approved_at)->toIso8601String(),
            'approved_by_name' => $i->approver?->name,
            'duration_ms' => $i->duration_ms,
            'credits_charged' => (float) $i->credits_charged,
        ];
    }
}
