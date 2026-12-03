<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Nota de una etapa del estudio (cédula 101, 102, 104, 105 y 116): cita, admisión, ejecución del técnico u
 * observación durante el procedimiento. Cada nota lleva autor y hora y no se sobrescribe: una corrección
 * es una nota nueva.
 */
class StudyNote extends Model
{
    public const STAGES = [
        'cita' => 'Cita',
        'admision' => 'Admisión',
        'ejecucion' => 'Ejecución',
        'observacion' => 'Observación del procedimiento',
    ];

    protected $fillable = ['study_id', 'user_id', 'stage', 'body'];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return array{id: int, stage: string, stage_label: string, body: string, author: ?string, at: string} */
    public function toPanel(): array
    {
        return [
            'id' => $this->id,
            'stage' => $this->stage,
            'stage_label' => self::STAGES[$this->stage] ?? $this->stage,
            'body' => $this->body,
            'author' => $this->author?->name,
            'at' => $this->created_at?->toIso8601String(),
        ];
    }
}
