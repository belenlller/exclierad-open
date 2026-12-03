<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Análisis de IA (MedGemma) de un estudio: guarda el texto generado y el estado del proceso
 * (processing/ready/error) para flujo asíncrono con aviso visual al médico.
 */
class StudyAiAnalysis extends Model
{
    protected $fillable = [
        'study_id',
        'study_image_id',
        'feature',
        'model',
        'status',
        'result_text',
        'clinical_info',
        'error_message',
        'duration_ms',
        'created_by',
    ];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function studyImage(): BelongsTo
    {
        return $this->belongsTo(StudyImage::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
