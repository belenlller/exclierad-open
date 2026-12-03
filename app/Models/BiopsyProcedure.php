<?php

namespace App\Models;

use App\Enums\BiopsyStage;
use App\Enums\StudyStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/**
 * Caso de biopsia (procedimiento intervencionista guiado por imagen), uno por estudio.
 *
 * El estudio se agenda y se cobra como cualquier otro (study_types.is_interventional); este
 * registro guarda lo propio del caso: preprocedimiento, operador, notificación al paciente y
 * cumplimiento de la recomendación. Lo demás vive en tablas que ya existían y se reutilizan:
 * consentimiento (consent_forms), pausa de seguridad (surgical_checklists.time_out), nota NOM-004
 * (clinical_notes) e insumos (study_material_consumptions).
 *
 * La etapa NO se guarda: stage() la deriva de los registros, así nunca se desincroniza.
 */
class BiopsyProcedure extends Model
{
    /** Tipo de consentimiento (consent_forms.type) y de nota (clinical_notes.type) del módulo. */
    public const CONSENT_TYPE = 'biopsia';

    public const NOTE_TYPE = 'procedimiento_biopsia';

    public const ORGANS = [
        'tiroides' => 'Tiroides',
        'mama' => 'Mama',
        'ganglio' => 'Ganglio linfático',
        'pulmon' => 'Pulmón',
        'higado' => 'Hígado',
        'hueso' => 'Hueso',
        'rinon' => 'Riñón',
        'partes_blandas' => 'Partes blandas',
        'otro' => 'Otro',
    ];

    public const LATERALITIES = [
        'derecha' => 'Derecha',
        'izquierda' => 'Izquierda',
        'bilateral' => 'Bilateral',
        'no_aplica' => 'No aplica',
    ];

    /** Clasificación previa por sistema (valores permitidos). */
    public const CLASSIFICATIONS = [
        'BI-RADS' => ['0', '1', '2', '3', '4', '4A', '4B', '4C', '5', '6'],
        'TI-RADS' => ['TR1', 'TR2', 'TR3', 'TR4', 'TR5'],
    ];

    public const ANTICOAGULANT_STATUS = [
        'ninguno' => 'Sin anticoagulantes ni antiagregantes',
        'suspendido' => 'Suspendido según protocolo',
        'activo' => 'Activo (riesgo valorado por el radiólogo)',
    ];

    /** Guía por imagen. La sugerida sale de la modalidad del tipo de estudio. */
    public const GUIDANCE = [
        'US' => 'Ultrasonido',
        'TC' => 'Tomografía computada',
        'ESTEREOTAXIA' => 'Estereotaxia (mastografía)',
        'RM' => 'Resonancia magnética',
    ];

    public const MODALITY_GUIDANCE = ['US' => 'US', 'TC' => 'TC', 'MG' => 'ESTEREOTAXIA', 'RM' => 'RM'];

    public const NOTIFICATION_CHANNELS = [
        'presencial' => 'Presencial',
        'telefono' => 'Teléfono',
        'correo' => 'Correo electrónico',
        'portal' => 'Portal del paciente',
    ];

    protected $fillable = [
        'study_id', 'folio', 'indication', 'target_organ', 'target_site', 'laterality',
        'prior_classification_system', 'prior_classification', 'anticoagulant_status',
        'anticoagulant_detail', 'allergies', 'preprocedure_by', 'preprocedure_at',
        'performed_by', 'performed_at', 'patient_notified_at', 'notified_by', 'notification_channel',
        'recommendation_done_at', 'recommendation_done_by', 'recommendation_note',
    ];

    protected function casts(): array
    {
        return [
            'preprocedure_at' => 'datetime',
            'performed_at' => 'datetime',
            'patient_notified_at' => 'datetime',
            'recommendation_done_at' => 'datetime',
        ];
    }

    // ── Relaciones ───────────────────────────────────────────────────────────

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function specimens(): HasMany
    {
        return $this->hasMany(BiopsySpecimen::class)->orderBy('sequence');
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(PathologyShipment::class)->orderBy('sent_at');
    }

    public function results(): HasMany
    {
        return $this->hasMany(PathologyResult::class)->orderByDesc('version');
    }

    public function currentResult(): HasOne
    {
        return $this->hasOne(PathologyResult::class)->where('is_current', true);
    }

    public function correlations(): HasMany
    {
        return $this->hasMany(RadpathCorrelation::class)->orderByDesc('version');
    }

    public function currentCorrelation(): HasOne
    {
        return $this->hasOne(RadpathCorrelation::class)->where('is_current', true);
    }

    public function preprocedureUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'preprocedure_by');
    }

    public function performer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }

    public function notifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'notified_by');
    }

    public function recommendationDoneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recommendation_done_by');
    }

    // ── Reglas del caso ──────────────────────────────────────────────────────

    /**
     * Abre (o recupera) el caso del estudio. El folio se asigna aquí, una sola vez:
     * BX-<año>-<consecutivo del año>.
     */
    public static function openFor(Study $study): self
    {
        return DB::transaction(function () use ($study) {
            $existing = self::where('study_id', $study->id)->lockForUpdate()->first();

            return $existing ?? self::create([
                'study_id' => $study->id,
                'folio' => self::nextFolio(self::class, 'BX'),
            ]);
        });
    }

    /** Consecutivo anual <PREFIJO>-<año>-NNNN sobre la columna `folio` del modelo dado. */
    public static function nextFolio(string $modelClass, string $prefix): string
    {
        $base = $prefix.'-'.now()->format('Y').'-';
        $last = $modelClass::where('folio', 'like', $base.'%')->orderByDesc('id')->value('folio');
        $n = $last ? ((int) substr($last, strlen($base))) + 1 : 1;

        return $base.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }

    /** Guía sugerida a partir de la modalidad del estudio (la nota registra la real). */
    public static function suggestedGuidance(Study $study): ?string
    {
        $code = $study->studyTypes->firstWhere('is_interventional', true)?->modality?->code;

        return self::MODALITY_GUIDANCE[$code] ?? null;
    }

    /** Consentimiento de biopsia FIRMADO del estudio (null si no hay). */
    public function signedConsent(): ?ConsentForm
    {
        return ConsentForm::where('study_id', $this->study_id)
            ->where('type', self::CONSENT_TYPE)
            ->whereNotNull('signed_at')
            ->latest('signed_at')
            ->first();
    }

    /** Nota del procedimiento vigente (borrador o finalizada). */
    public function currentNote(): ?ClinicalNote
    {
        return ClinicalNote::where('study_id', $this->study_id)
            ->where('type', self::NOTE_TYPE)
            ->where('is_current', true)
            ->first();
    }

    /** ¿La pausa de seguridad está completa? Es BLOQUEANTE para registrar muestras. */
    public function pauseComplete(): bool
    {
        $this->loadMissing('study.surgicalChecklist');

        return (bool) $this->study?->surgicalChecklist?->isBiopsyPauseComplete();
    }

    /** Cerrado = paciente notificado y recomendación cumplida (el alta no exige acción). */
    public function isClosed(): bool
    {
        $correlation = $this->currentCorrelation;

        return $correlation !== null
            && $this->patient_notified_at !== null
            && ($correlation->recommendation === 'alta' || $this->recommendation_done_at !== null);
    }

    public function stage(): BiopsyStage
    {
        $this->loadMissing(['study.surgicalChecklist', 'specimens', 'currentResult', 'currentCorrelation']);

        if ($this->study?->status === StudyStatus::CANCELADO) {
            return BiopsyStage::CANCELADA;
        }

        $result = $this->currentResult;
        $correlation = $this->currentCorrelation;

        // Una correlación solo cuenta si es sobre el resultado VIGENTE (un resultado corregido la reabre).
        if ($result && $correlation && $correlation->pathology_result_id === $result->id) {
            return $this->isClosed() ? BiopsyStage::CERRADA : BiopsyStage::SEGUIMIENTO;
        }
        if ($result) {
            return BiopsyStage::POR_CORRELACIONAR;
        }
        // Las muestras anuladas no cuentan: si todas se anularon, el caso vuelve a la toma.
        $specimens = $this->specimens->whereNull('voided_at');
        if ($specimens->isNotEmpty()) {
            return $specimens->contains(fn ($s) => $s->pathology_shipment_id === null)
                ? BiopsyStage::POR_ENVIAR
                : BiopsyStage::EN_PATOLOGIA;
        }
        if ($this->pauseComplete()) {
            return BiopsyStage::TOMA;
        }

        return $this->preprocedure_at ? BiopsyStage::PREPROCEDIMIENTO : BiopsyStage::AGENDADA;
    }

    /** Etapa de un estudio intervencionista que quizá aún no tiene caso abierto. */
    public static function stageForStudy(Study $study): BiopsyStage
    {
        if ($study->biopsyProcedure) {
            return $study->biopsyProcedure->stage();
        }

        return $study->status === StudyStatus::CANCELADO ? BiopsyStage::CANCELADA : BiopsyStage::AGENDADA;
    }
}
