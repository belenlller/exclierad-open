<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Protocolo de un tipo de estudio (cédula 98 y 108): preparación del paciente, técnica, si lleva medio de
 * contraste, el consentimiento que pide y los pasos que el técnico marca antes de dar el estudio por
 * terminado. Guía el flujo: sin consentimiento firmado no se inicia y sin los pasos no se termina.
 */
class StudyProtocol extends Model
{
    protected $fillable = [
        'study_type_id', 'name', 'preparation', 'technique', 'requires_contrast', 'consent_type',
        'consent_text', 'steps', 'label_copies', 'active',
    ];

    protected function casts(): array
    {
        return [
            'requires_contrast' => 'boolean',
            'steps' => 'array',
            'label_copies' => 'integer',
            'active' => 'boolean',
        ];
    }

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }

    /** @return list<string> pasos sin vacíos */
    public function stepList(): array
    {
        return array_values(array_filter(array_map(fn ($s) => trim((string) $s), (array) $this->steps), fn ($s) => $s !== ''));
    }
}
