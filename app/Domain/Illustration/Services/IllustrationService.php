<?php

namespace App\Domain\Illustration\Services;

use App\Domain\Ai\Enums\AiFeature;
use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Services\AiCreditService;
use App\Domain\Illustration\Exceptions\IllustrationException;
use App\Domain\Illustration\Exceptions\IllustrationRefusedException;
use App\Domain\Illustration\IllustrationStage;
use App\Domain\Illustration\MammographyFinding;
use App\Models\AiModel;
use App\Models\AiUsageLog;
use App\Models\AuditLog;
use App\Models\ConsentForm;
use App\Models\LegalDocument;
use App\Models\Study;
use App\Models\StudyIllustration;
use App\Services\DocumentSealService;
use App\Support\DemoAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Ilustración para paciente en mastografía: candados, generación, aprobación y descarte.
 *
 * Lo que este servicio garantiza (cada punto tiene prueba en MammographyIllustrationTest):
 *  - Sin consentimiento `ilustracion_mastografia` FIRMADO del estudio no se llama al modelo.
 *  - Al modelo va SOLO el recorte de la zona; el resultado se pega en su sitio con máscara
 *    desvanecida. Si altera el tejido fuera de la zona por encima del umbral, se reintenta UNA vez;
 *    si vuelve a fallar, queda `rejected` con el motivo y sin imagen.
 *  - Toda imagen servida lleva el rótulo quemado; la cruda del modelo se guarda y no se sirve.
 *  - Nada se escribe en la interpretación, el informe, `study_images`, `clinical_files` ni el PACS.
 *  - Cada llamada al modelo queda en el monedero de IA con los tokens REALES de la respuesta.
 *  - Generar, rechazar, aprobar y descartar quedan en `audit_log` (append-only).
 *  - Una etapa que se quedó «en proceso» porque murió la petición (recarga de PHP-FPM, red) se da
 *    por interrumpida: error visible, sin cobro nuevo, descartable, y deja de ocupar su etapa. Un
 *    resultado que llegue tarde ya no la revive.
 */
class IllustrationService
{
    public const CONSENT_TYPE = 'ilustracion_mastografia';

    public const CONSENT_TEMPLATE_CODE = 'consentimiento-ilustracion-mastografia';

    /** Etapas por lote. */
    public const MAX_STAGES = 3;

    /** Filas por lote, contando reintentos de etapas rechazadas (tope de costo). */
    public const MAX_ROWS_PER_BATCH = 6;

    /** Intentos por etapa: el original y un reintento si la deriva pasa del umbral. */
    public const MAX_ATTEMPTS = 2;

    /** Lo que ve el médico en una etapa interrumpida. */
    public const INTERRUPTED_MESSAGE = 'La generación se interrumpió; vuelva a generar esta etapa.';

    /**
     * Lo que ve el médico cuando falla el proveedor de IA. El mensaje del proveedor (red, HTTP, configuración)
     * solo va al log: no se guarda en el registro que ve el médico ni viaja al navegador.
     */
    public const PROVIDER_ERROR_MESSAGE = 'El servicio de IA no respondió; vuelva a generar esta etapa. Si se repite, avise a sistemas.';

    /** Campos de costo y de auditoría que se anotan aunque la etapa ya no esté «en proceso». */
    private const TRACE_FIELDS = [
        'attempts', 'drift_scores', 'raw_path',
        'ai_usage_log_ids', 'input_tokens', 'output_tokens', 'credits_charged', 'duration_ms',
    ];

    public function __construct(
        private readonly MammographySources $sources,
        private readonly IllustrationImaging $imaging,
        private readonly IllustrationStamp $stamp,
        private readonly IllustrationModelClient $model,
        private readonly AiCreditService $credits,
        private readonly DocumentSealService $seals,
    ) {}

    // ── Disponibilidad ───────────────────────────────────────────────────────

    public function isMammography(Study $study): bool
    {
        return $study->studyTypes()->whereHas('modality', fn ($q) => $q->where('code', 'MG'))->exists();
    }

    /** Base con pacientes reales y sin autorización expresa para mandar imágenes fuera. */
    public function liveBlocked(): bool
    {
        return DemoAccess::clinicLive() && ! (bool) config('services.illustration.allow_live_patients', false);
    }

    public function aiModel(): ?AiModel
    {
        return AiModel::where('slug', $this->model->model())->where('is_active', true)->first();
    }

    /**
     * Qué falta para poder generar, en palabras para la pantalla. Nunca revela la llave, solo si está.
     *
     * @return array{available: bool, reason: ?string, reasons: list<string>, model_configured: bool}
     */
    public function availability(Study $study): array
    {
        $reasons = [];
        if (! $this->isMammography($study)) {
            $reasons[] = 'Este estudio no tiene un servicio de mastografía (MG).';
        }
        if (! $this->model->isConfigured()) {
            $reasons[] = 'No disponible: falta configurar en el servidor la llave del servicio de imágenes (Gemini).';
        }
        if (! $this->aiModel()) {
            $reasons[] = 'No disponible: el modelo de imagen no está dado de alta en el catálogo de Créditos IA.';
        }
        if ($this->liveBlocked()) {
            $reasons[] = 'No disponible: esta base tiene pacientes reales y mandar sus imágenes a un servicio externo está pendiente de autorización.';
        }

        return [
            'available' => $reasons === [],
            'reason' => $reasons[0] ?? null,
            'reasons' => $reasons,
            'model_configured' => $this->model->isConfigured(),
        ];
    }

    // ── Consentimiento ───────────────────────────────────────────────────────

    public function signedConsent(Study $study): ?ConsentForm
    {
        return ConsentForm::where('study_id', $study->id)
            ->where('type', self::CONSENT_TYPE)
            ->whereNotNull('signed_at')
            ->latest('id')
            ->first();
    }

    public function latestConsent(Study $study): ?ConsentForm
    {
        return ConsentForm::where('study_id', $study->id)->where('type', self::CONSENT_TYPE)->latest('id')->first();
    }

    /** Plantilla legal del consentimiento (editable en Doc. Legales; se crea si falta). */
    public static function consentTemplate(): LegalDocument
    {
        return LegalDocument::firstOrCreate(['code' => self::CONSENT_TEMPLATE_CODE], [
            'title' => 'Consentimiento para ilustración generada a partir de mi mastografía',
            'version' => 1,
            'active' => true,
            'content' => 'Yo, {paciente}, autorizo que el médico radiólogo de {centro} genere, a partir de una zona de mi '
                .'mastografía, una ILUSTRACIÓN de cómo suele verse en general un hallazgo de ese tipo en distintas etapas, '
                ."con el único fin de explicármelo.\n\n"
                ."Se me explicó que:\n"
                .'- La ilustración es una imagen generada por computadora. No es una predicción de mi caso, no es un '
                ."diagnóstico y no sustituye el informe de mi estudio.\n"
                .'- Para generarla se envía a un servicio externo de inteligencia artificial un recorte de la imagen, sin '
                ."mi nombre ni otros datos que me identifiquen.\n"
                .'- La ilustración no forma parte de las imágenes de mi estudio, no se envía al sistema de imágenes (PACS) '
                ."ni se agrega a mi informe; queda archivada como constancia de lo que se me mostró.\n"
                ."- Puedo negarme sin que eso afecte mi atención.\n\n"
                .'Fecha: {fecha}.',
        ]);
    }

    /** Crea el consentimiento desde la plantilla, o devuelve el existente (no duplica). */
    public function prepareConsent(Study $study): ConsentForm
    {
        if ($existing = $this->latestConsent($study)) {
            return $existing;
        }

        $template = self::consentTemplate();
        $content = strtr($template->content, [
            '{paciente}' => (string) $study->patient?->full_name,
            '{centro}' => (string) brand('clinic_name'),
            '{fecha}' => Carbon::now()->format('d/m/Y'),
        ])."\n\n(Plantilla «{$template->title}» v{$template->version})";

        $consent = ConsentForm::create([
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'created_by' => Auth::id(),
            'type' => self::CONSENT_TYPE,
            'content' => $content,
        ]);

        $this->audit($study, 'CONSENT_CREATED', "Consentimiento #{$consent->id} de ilustración para paciente (pendiente de firma)", ConsentForm::class, $consent->id);

        return $consent;
    }

    /** Marca firmado (firma en papel recabada en consulta), con testigo opcional y bitácora. */
    public function signConsent(Study $study, ConsentForm $consent, ?string $witness): ConsentForm
    {
        if ($consent->signed_at) {
            throw new IllustrationException('Este consentimiento ya está firmado.');
        }

        $consent->update(['signed_at' => Carbon::now(), 'witness' => $witness]);

        $this->audit($study, 'CONSENT_SIGNED', "Consentimiento '{$consent->type}' firmado".($witness ? " (testigo: {$witness})" : ''), ConsentForm::class, $consent->id);

        return $consent->fresh();
    }

    // ── Generación ───────────────────────────────────────────────────────────

    /**
     * Genera UNA etapa (una llamada por petición: tres etapas con reintento no caben en el tiempo de
     * una sola petición). Devuelve la fila en su estado final: ready, rejected o error.
     */
    public function generate(
        Study $study,
        array $view,
        MammographyFinding $finding,
        IllustrationStage $stage,
        array $region,
        ?string $notes,
        string $batchUid,
        ConsentForm $consent,
    ): StudyIllustration {
        $region = IllustrationImaging::clampRegion($region);
        $threshold = (float) config('services.illustration.drift_threshold', 0.06);

        $ill = StudyIllustration::create([
            'study_id' => $study->id,
            'patient_id' => $study->patient_id,
            'consent_form_id' => $consent->id,
            'batch_uid' => $batchUid,
            'stage_no' => $stage->order(),
            'finding_key' => $finding->value,
            'finding_label' => $finding->label(),
            'stage_key' => $stage->value,
            'stage_label' => $stage->label(),
            'source' => array_intersect_key($view, array_flip(['key', 'type', 'study_uid', 'series_uid', 'instance_uid', 'study_image_id', 'idx'])),
            'source_label' => $view['label'] ?? null,
            'region' => $region,
            'notes' => $notes,
            'model_slug' => $this->model->model(),
            'drift_threshold' => $threshold,
            'status' => StudyIllustration::STATUS_PROCESSING,
            'created_by' => Auth::id(),
        ]);

        $inicio = microtime(true);
        $disk = $this->disk();
        $base = "illustrations/{$study->id}/".Str::uuid();
        $usageIds = [];
        $tokensIn = 0;
        $tokensOut = 0;
        $creditos = 0.0;

        try {
            $aiModel = $this->aiModel() ?? throw new IllustrationException('El modelo de imagen no está en el catálogo de Créditos IA.');

            $work = $this->imaging->loadWorking($this->sources->fetch($study, $view), (int) config('services.illustration.work_max_side', 2048));
            $g = $this->imaging->geometry(imagesx($work), imagesy($work), $region,
                (float) config('services.illustration.crop_margin', 2.0), (int) config('services.illustration.min_crop_px', 192));
            // Zona casi toda fondo: el modelo dibujaría un hallazgo sobre el aire. La pantalla ya avisa y
            // no deja generar; esto es el candado del servidor, antes de gastar una sola llamada.
            $tissue = $this->imaging->tissueFraction($this->imaging->tissueMap($work), $region);
            $minTissue = (float) config('services.illustration.min_tissue_fraction', 0.2);
            if ($tissue !== null && $tissue < $minTissue) {
                $this->settle($ill, [
                    'status' => StudyIllustration::STATUS_REJECTED,
                    'crop' => $g,
                    'disk' => $disk,
                    'refusal_reason' => sprintf(
                        'La zona marcada es casi toda fondo (%s de tejido; mínimo %s). Muévala sobre la mama y vuelva a generar.',
                        number_format($tissue * 100, 0).' %', number_format($minTissue * 100, 0).' %',
                    ),
                    ...$this->costFields($usageIds, $tokensIn, $tokensOut, $creditos, $inicio),
                ]);
                $this->audit($study, 'ILLUSTRATION_REJECTED', "Ilustración no generada: zona sobre el fondo · {$finding->label()} · {$stage->label()} · folio {$ill->id}", StudyIllustration::class, $ill->id);

                return $ill->fresh();
            }

            $crop = $this->imaging->crop($work, $g);
            $input = $this->imaging->toModelInput($crop, (int) config('services.illustration.model_side', 1024));
            $prompt = $this->model->instruction($finding, $stage, $g);

            Storage::disk($disk)->put("{$base}_input.png", $input);
            $ill->update(['crop' => $g, 'prompt_sent' => $prompt, 'disk' => $disk, 'input_path' => "{$base}_input.png"]);

            $scores = [];
            $gen = null;
            $raw = null;
            for ($intento = 1; $intento <= self::MAX_ATTEMPTS; $intento++) {
                $t0 = microtime(true);
                try {
                    $res = $this->model->edit($input, $prompt);
                } catch (IllustrationRefusedException $e) {
                    // Sin imagen: se archiva el motivo; el monedero registra los tokens reales sin cobrar.
                    $usageIds[] = $this->charge($aiModel, $study, $ill, $e->usage, $t0, true)->id;
                    $tokensIn += $e->usage['input_tokens'];
                    $tokensOut += $e->usage['output_tokens'];
                    $settled = $this->settle($ill, [
                        'status' => StudyIllustration::STATUS_REJECTED,
                        'attempts' => $intento,
                        'drift_scores' => $scores,
                        'refusal_reason' => mb_substr($e->getMessage(), 0, 500),
                        ...$this->costFields($usageIds, $tokensIn, $tokensOut, $creditos, $inicio),
                    ]);
                    $this->audit($study, $settled ? 'ILLUSTRATION_REJECTED' : 'ILLUSTRATION_LATE_RESULT', ($settled ? 'Ilustración rechazada por el modelo' : 'Rechazo tardío de una etapa ya interrumpida o descartada; no cambia su estado')." · {$finding->label()} · {$stage->label()} · folio {$ill->id}", StudyIllustration::class, $ill->id);

                    return $ill->fresh();
                }

                $log = $this->charge($aiModel, $study, $ill, $res, $t0, false);
                $usageIds[] = $log->id;
                $tokensIn += $res['input_tokens'];
                $tokensOut += $res['output_tokens'];
                $creditos += (float) $log->credits_input + (float) $log->credits_output;

                $raw = $res['binary'];
                $gen = $this->imaging->fitGenerated($raw, $g['side']);
                $scores[] = $this->imaging->drift($crop, $gen, $g);
                if (end($scores) <= $threshold) {
                    break;
                }
                $gen = null;
            }

            // La cruda del ÚLTIMO intento se guarda siempre (auditoría), aunque se rechace. No se sirve.
            Storage::disk($disk)->put("{$base}_raw.img", (string) $raw);

            if ($gen === null) {
                $settled = $this->settle($ill, [
                    'status' => StudyIllustration::STATUS_REJECTED,
                    'attempts' => count($scores),
                    'drift_scores' => $scores,
                    'raw_path' => "{$base}_raw.img",
                    'refusal_reason' => sprintf(
                        'La ilustración alteró la imagen fuera de la zona marcada en %d intentos (deriva %s; máximo permitido %s). No se muestra: pruebe con otra zona o un círculo más chico.',
                        count($scores), implode(' y ', array_map(fn ($s) => number_format($s * 100, 1).' %', $scores)), number_format($threshold * 100, 1).' %',
                    ),
                    ...$this->costFields($usageIds, $tokensIn, $tokensOut, $creditos, $inicio),
                ]);
                $this->audit($study, $settled ? 'ILLUSTRATION_REJECTED' : 'ILLUSTRATION_LATE_RESULT', ($settled ? 'Ilustración rechazada por deriva' : 'Rechazo tardío de una etapa ya interrumpida o descartada; no cambia su estado')." · {$finding->label()} · {$stage->label()} · folio {$ill->id}", StudyIllustration::class, $ill->id);

                return $ill->fresh();
            }

            $composite = $this->imaging->recompose($work, $gen, $g);
            $stamped = $this->stamp->stamp($composite, $this->stampDetails($ill, $finding, $stage), [
                'x' => $g['x'] + $g['ccx'], 'y' => $g['y'] + $g['ccy'], 'r' => $g['r'],
            ]);
            Storage::disk($disk)->put("{$base}_stamped.jpg", $stamped['binary']);

            $settled = $this->settle($ill, [
                'status' => StudyIllustration::STATUS_READY,
                'attempts' => count($scores),
                'drift_scores' => $scores,
                'raw_path' => "{$base}_raw.img",
                'stamped_path' => "{$base}_stamped.jpg",
                'stamp_text' => $stamped['text'],
                'mime' => 'image/jpeg',
                'width_px' => $stamped['width'],
                'height_px' => $stamped['height'],
                'size_bytes' => strlen($stamped['binary']),
                'content_sha256' => hash('sha256', $stamped['binary']),
                ...$this->costFields($usageIds, $tokensIn, $tokensOut, $creditos, $inicio),
            ]);

            $this->audit($study, $settled ? 'ILLUSTRATION_GENERATED' : 'ILLUSTRATION_LATE_RESULT', ($settled ? 'Ilustración generada' : 'Imagen tardía de una etapa ya interrumpida o descartada; no se muestra')." · {$finding->label()} · {$stage->label()} · folio {$ill->id}", StudyIllustration::class, $ill->id);
        } catch (\Throwable $e) {
            Log::warning('Ilustración: falla técnica', ['illustration' => $ill->id, 'error' => $e->getMessage()]);
            if (isset($aiModel) && $e instanceof AiProviderException) {
                // El proveedor falló: queda en la bitácora de IA como error y sin cobro.
                $usageIds[] = $this->charge($aiModel, $study, $ill, ['input_tokens' => 0, 'output_tokens' => 0], $inicio, true)->id;
            }
            $settled = $this->settle($ill, [
                'status' => StudyIllustration::STATUS_ERROR,
                // Solo mensajes pensados para la pantalla; el resto (también el del proveedor de IA) puede traer
                // rutas o detalles internos y queda solo en el log de arriba.
                'error_message' => mb_substr(match (true) {
                    $e instanceof IllustrationException => $e->getMessage(),
                    $e instanceof AiProviderException => self::PROVIDER_ERROR_MESSAGE,
                    default => 'Falla técnica al generar la ilustración.',
                }, 0, 1000),
                ...$this->costFields($usageIds, $tokensIn, $tokensOut, $creditos, $inicio),
            ]);
            if ($settled) {
                $this->audit($study, 'ILLUSTRATION_ERROR', "Ilustración con falla técnica · {$finding->label()} · {$stage->label()} · folio {$ill->id}", StudyIllustration::class, $ill->id);
            }
        }

        return $ill->fresh();
    }

    /**
     * Cierra la etapa SOLO si sigue «en proceso». Si mientras se generaba se dio por interrumpida (pasó
     * el tiempo límite o el médico la reintentó) o se descartó, el resultado tardío no la revive: no se
     * cambia su estado ni se enseña la imagen; solo se anotan el costo real y lo que sirve de auditoría.
     * Así no quedan dos imágenes de la misma etapa en un lote ni vuelve una que el médico ya descartó.
     */
    private function settle(StudyIllustration $ill, array $fields): bool
    {
        return DB::transaction(function () use ($ill, $fields) {
            $row = StudyIllustration::whereKey($ill->id)->lockForUpdate()->first();
            if ($row && $row->status === StudyIllustration::STATUS_PROCESSING) {
                $row->update($fields);

                return true;
            }
            if ($row && ! $row->isApproved()) {
                $trace = array_intersect_key($fields, array_flip(self::TRACE_FIELDS));
                if ($trace !== []) {
                    $row->update($trace);
                }
            }
            Log::warning('Ilustración: resultado tardío de una etapa que ya no estaba en proceso', ['illustration' => $ill->id, 'status' => $row?->status]);

            return false;
        });
    }

    // ── Etapas interrumpidas ─────────────────────────────────────────────────

    /** Segundos tras los que una etapa «en proceso» se da por interrumpida (nunca menos de 30). */
    public function processingTimeout(): int
    {
        return max(30, (int) config('services.illustration.processing_timeout', 180));
    }

    /**
     * Da por interrumpidas las etapas «en proceso» del estudio más viejas que el tiempo límite: la
     * petición que las generaba murió (el 2026-11-20 una recarga de PHP-FPM mató una a los 10 s y la
     * fila quedó «en proceso» para siempre, sin Aprobar ni Descartar). Se llama al listar y al
     * generar, así que no depende de un cron. Devuelve cuántas cerró.
     */
    public function expireStale(Study $study): int
    {
        $limit = $this->processingTimeout();
        $ids = StudyIllustration::where('study_id', $study->id)
            ->where('status', StudyIllustration::STATUS_PROCESSING)
            ->where('created_at', '<', Carbon::now()->subSeconds($limit))
            ->pluck('id');

        $n = 0;
        foreach ($ids as $id) {
            $n += $this->interrupt((int) $id, "sin respuesta en más de {$limit} s") ? 1 : 0;
        }

        return $n;
    }

    /**
     * El médico pidió reintentar una etapa cuya petición falló (red, 5xx) y que sigue «en proceso».
     * Se da por interrumpida para que el reintento ocupe su lugar en el lote. Si la petición vieja aún
     * vivía, su resultado llega tarde y ya no se muestra (settle).
     */
    public function interruptForRetry(StudyIllustration $ill): bool
    {
        return $this->interrupt($ill->id, 'el médico reintentó la etapa');
    }

    /**
     * Pasa UNA fila de «en proceso» a error, de forma atómica (si dos pantallas la ven a la vez, solo
     * una la cierra y deja UNA entrada en la bitácora). No cobra nada: si antes de morir la petición
     * alcanzó a registrar cobros (tokens reales), se atribuyen a la fila para que su costo sea el real.
     */
    private function interrupt(int $id, string $why): bool
    {
        $closed = StudyIllustration::whereKey($id)
            ->where('status', StudyIllustration::STATUS_PROCESSING)
            ->update([
                'status' => StudyIllustration::STATUS_ERROR,
                'error_message' => self::INTERRUPTED_MESSAGE,
            ]);
        if ($closed !== 1) {
            return false;
        }

        $ill = StudyIllustration::with('study')->findOrFail($id);
        $logs = AiUsageLog::where('context', "ilustracion_{$ill->id}_estudio_{$ill->study_id}")->get();
        if ($logs->isNotEmpty()) {
            $charged = $logs->where('is_error', false);
            $ill->update([
                'ai_usage_log_ids' => $logs->pluck('id')->all(),
                'input_tokens' => (int) $logs->sum('input_tokens'),
                'output_tokens' => (int) $logs->sum('output_tokens'),
                'credits_charged' => round((float) $charged->sum('credits_input') + (float) $charged->sum('credits_output'), 4),
            ]);
        }

        $this->audit($ill->study, 'ILLUSTRATION_INTERRUPTED', "Ilustración interrumpida ({$why}) · {$ill->finding_label} · {$ill->stage_label} · folio {$ill->id}", StudyIllustration::class, $ill->id);

        return true;
    }

    // ── Aprobar / descartar ──────────────────────────────────────────────────

    /** Aprobar: el médico la valida para enseñarla. Se sella; las otras etapas del lote siguen vivas. */
    public function approve(StudyIllustration $ill, ?string $note = null): StudyIllustration
    {
        if ($ill->status !== StudyIllustration::STATUS_READY) {
            throw new IllustrationException('Solo se puede aprobar una ilustración lista para revisión.');
        }

        $ill->update([
            'status' => StudyIllustration::STATUS_APPROVED,
            'approved_by' => Auth::id(),
            'approved_at' => Carbon::now(),
            'approval_note' => $note,
        ]);
        $ill->refresh();

        $this->seals->seal($ill, $ill->sealPayload());

        $this->audit($ill->study, 'ILLUSTRATION_APPROVED', "Ilustración aprobada · {$ill->finding_label} · {$ill->stage_label} · folio {$ill->id}", StudyIllustration::class, $ill->id);

        return $ill;
    }

    /** Descartar una que no se va a enseñar. Una aprobada no se descarta: es constancia. */
    public function discard(StudyIllustration $ill, ?string $why = null): StudyIllustration
    {
        if ($ill->isApproved()) {
            throw new IllustrationException('Una ilustración aprobada queda archivada como constancia y no se retira. Genere otra si hace falta.');
        }
        if ($ill->status === StudyIllustration::STATUS_DISCARDED) {
            return $ill;
        }

        $ill->update(['status' => StudyIllustration::STATUS_DISCARDED, 'discarded_at' => Carbon::now()]);

        $this->audit($ill->study, 'ILLUSTRATION_DISCARDED', "Ilustración descartada · folio {$ill->id}".($why ? " ({$why})" : ''), StudyIllustration::class, $ill->id);

        return $ill->fresh();
    }

    public function verify(StudyIllustration $ill): ?bool
    {
        return $this->seals->verify($ill, $ill->sealPayload());
    }

    // ── Utilidades ───────────────────────────────────────────────────────────

    /** Disco PRIVADO para los archivos. Nunca el público. */
    private function disk(): string
    {
        $disk = (string) config('services.illustration.disk', 'local');
        if ($disk === 'public') {
            throw new IllustrationException('Las ilustraciones no pueden guardarse en el disco público.');
        }

        return $disk;
    }

    /** Datos del caso que van quemados al pie, debajo del aviso. */
    private function stampDetails(StudyIllustration $ill, MammographyFinding $finding, IllustrationStage $stage): array
    {
        return [
            sprintf('Médico: %s · Folio %d · %s', Auth::user()?->name ?? 'Sin firmar', $ill->id, Carbon::now()->format('d/m/Y H:i')),
            sprintf('Hallazgo: %s · %s (evolución típica, no su caso)', $finding->label(), $stage->label()),
        ];
    }

    private function charge(AiModel $aiModel, Study $study, StudyIllustration $ill, array $usage, float $t0, bool $isError)
    {
        return $this->credits->chargeUsage(
            $aiModel,
            (int) ($usage['input_tokens'] ?? 0),
            (int) ($usage['output_tokens'] ?? 0),
            AiFeature::ILUSTRACION_MASTOGRAFIA->value,
            Auth::id(),
            $study->branch_id,
            "ilustracion_{$ill->id}_estudio_{$study->id}",
            (int) round((microtime(true) - $t0) * 1000),
            $isError,
        );
    }

    private function costFields(array $usageIds, int $in, int $out, float $credits, float $inicio): array
    {
        return [
            'ai_usage_log_ids' => $usageIds,
            'input_tokens' => $in,
            'output_tokens' => $out,
            'credits_charged' => round($credits, 4),
            'duration_ms' => (int) round((microtime(true) - $inicio) * 1000),
        ];
    }

    private function audit(?Study $study, string $action, string $description, ?string $modelType = null, ?int $modelId = null): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'description' => $description,
            'patient_id' => $study?->patient_id,
            'study_id' => $study?->id,
            'model_type' => $modelType,
            'model_id' => $modelId,
            'ip_address' => request()?->ip(),
            'user_agent' => mb_substr((string) request()?->userAgent(), 0, 500),
        ]);
    }
}
