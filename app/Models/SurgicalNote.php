<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Nota quirúrgica estructurada (patrón Exclie + NOM-004 §8.8).
 * Una por procedimiento; finalizada = inmutable.
 */
class SurgicalNote extends Model
{
    protected $fillable = [
        'study_id', 'created_by',
        // Equipo quirúrgico por catálogo (hereda de la cirugía); columnas de texto = legado.
        'surgeon_id', 'assistant_surgeon_id', 'anesthesiologist_id', 'instrumentista_id', 'circulante_id',
        'surgeon', 'anesthesiologist', 'assistants',
        'diagnosis_pre_op', 'diagnosis_post_op', 'operacion_planeada', 'operacion_realizada',
        'surgery_time', 'findings', 'procedure_description', 'gauze_count', 'bleeding_ml',
        'pathology_specimens', 'incidents', 'plan_postoperatorio', 'pronostico',
        'finalized_at', 'approved_by',
    ];

    protected function casts(): array
    {
        return [
            'surgery_time' => 'integer',
            'bleeding_ml' => 'integer',
            'finalized_at' => 'datetime',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function surgeonRef(): BelongsTo
    {
        return $this->belongsTo(Surgeon::class, 'surgeon_id');
    }

    public function assistantSurgeon(): BelongsTo
    {
        return $this->belongsTo(Surgeon::class, 'assistant_surgeon_id');
    }

    public function anesthesiologistRef(): BelongsTo
    {
        return $this->belongsTo(Anesthesiologist::class, 'anesthesiologist_id');
    }

    public function instrumentista(): BelongsTo
    {
        return $this->belongsTo(Nurse::class, 'instrumentista_id');
    }

    public function circulante(): BelongsTo
    {
        return $this->belongsTo(Nurse::class, 'circulante_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Usuario que APROBÓ/validó (puede diferir del autor). */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
