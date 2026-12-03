<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ilustración para paciente (mastografía): cómo se ve TÍPICAMENTE un tipo de hallazgo en etapas
 * más avanzadas, generada sobre una zona marcada por el radiólogo. Es apoyo para explicar, no
 * diagnóstico: no se escribe en la interpretación, no es imagen del estudio y no entra al PACS.
 *
 * Guarda la imagen y su procedencia (vista, zona, instrucción literal, deriva medida, quién la
 * generó y quién la aprobó). Solo la versión ROTULADA tiene URL; la cruda del modelo y el recorte
 * de entrada se guardan para auditoría y no tienen ruta.
 */
class StudyIllustration extends Model
{
    public const STATUS_PROCESSING = 'processing';

    public const STATUS_READY = 'ready';

    /** El modelo no devolvió imagen o la devolvió alterando la anatomía fuera de la zona. */
    public const STATUS_REJECTED = 'rejected';

    /** Falla técnica (red, proveedor, imagen de origen ilegible). */
    public const STATUS_ERROR = 'error';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_DISCARDED = 'discarded';

    protected $fillable = [
        'study_id', 'patient_id', 'consent_form_id', 'batch_uid', 'stage_no',
        'finding_key', 'finding_label', 'stage_key', 'stage_label',
        'source', 'source_label', 'region', 'crop', 'notes',
        'model_slug', 'prompt_sent', 'stamp_text',
        'attempts', 'drift_scores', 'drift_threshold',
        'status', 'refusal_reason', 'error_message',
        'disk', 'input_path', 'raw_path', 'stamped_path', 'mime', 'width_px', 'height_px',
        'size_bytes', 'content_sha256',
        'input_tokens', 'output_tokens', 'credits_charged', 'ai_usage_log_ids', 'duration_ms',
        'created_by', 'approved_by', 'approved_at', 'approval_note', 'discarded_at',
    ];

    /**
     * Nada de rutas de archivo hacia el navegador: aunque alguien serialice el modelo entero por
     * error, la cruda y el recorte no salen.
     */
    protected $hidden = ['disk', 'input_path', 'raw_path', 'stamped_path', 'prompt_sent', 'ai_usage_log_ids'];

    protected function casts(): array
    {
        return [
            'source' => 'array',
            'region' => 'array',
            'crop' => 'array',
            'drift_scores' => 'array',
            'ai_usage_log_ids' => 'array',
            'drift_threshold' => 'decimal:4',
            'credits_charged' => 'decimal:4',
            'approved_at' => 'datetime',
            'discarded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Una ilustración aprobada es la constancia de lo que se le enseñó a la paciente en una
        // fecha concreta: no se edita ni se descarta. Para cambiarla se genera otra.
        static::updating(function (self $ill) {
            if ($ill->getOriginal('status') === self::STATUS_APPROVED) {
                throw new \RuntimeException('Una ilustración aprobada no se modifica: genere una nueva.');
            }
        });

        // Y no se borra (tampoco hay ruta para borrar ninguna).
        static::deleting(function (self $ill) {
            if ($ill->getOriginal('status') === self::STATUS_APPROVED) {
                throw new \RuntimeException('Una ilustración aprobada no se borra: queda como constancia.');
            }
        });
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    /** ¿Tiene imagen que se pueda enseñar? Solo lista para revisión o aprobada. */
    public function isServable(): bool
    {
        return in_array($this->status, [self::STATUS_READY, self::STATUS_APPROVED], true)
            && (bool) $this->stamped_path;
    }

    /** URL de la imagen ROTULADA, versionada por contenido. La cruda no tiene URL a propósito. */
    public function url(): ?string
    {
        if (! $this->isServable()) {
            return null;
        }

        return route('illustrations.image', [
            'studyIllustration' => $this->id,
            'v' => substr((string) $this->content_sha256, 0, 8) ?: '0',
        ]);
    }

    /**
     * Lo que se sella al aprobar: la imagen servida y todo lo que explica cómo se produjo. Alterar
     * cualquiera de estas cosas después rompe la verificación.
     */
    public function sealPayload(): array
    {
        return [
            'study_id' => $this->study_id,
            'patient_id' => $this->patient_id,
            'consent_form_id' => $this->consent_form_id,
            'finding_key' => $this->finding_key,
            'stage_key' => $this->stage_key,
            'source' => $this->source,
            'region' => $this->region,
            'model_slug' => $this->model_slug,
            'prompt_sent' => $this->prompt_sent,
            'stamp_text' => $this->stamp_text,
            'content_sha256' => $this->content_sha256,
            'approved_by' => $this->approved_by,
            'approved_at' => optional($this->approved_at)->toIso8601String(),
        ];
    }
}
