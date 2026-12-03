<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Regla de conflicto entre pruebas o restricción por paciente (matriz 2, renglón 52). */
class TestConflictRule extends Model
{
    public const TYPES = [
        'exclusion' => 'Exclusión: no las dos dentro de N horas',
        'min_interval' => 'Intervalo mínimo: al menos N horas entre las dos',
        'max_interval' => 'Intervalo máximo: la segunda dentro de N horas después de la primera',
        'patient' => 'Solo a ciertos pacientes (sexo y edad)',
    ];

    protected $fillable = ['type', 'study_type_id', 'other_study_type_id', 'hours', 'allowed_gender', 'min_age', 'max_age', 'message', 'active', 'created_by'];

    protected $casts = ['active' => 'boolean'];

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }

    public function otherStudyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class, 'other_study_type_id');
    }
}
