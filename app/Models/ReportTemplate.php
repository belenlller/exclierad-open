<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Plantilla de reporte de interpretación (global institucional o personal del médico). */
class ReportTemplate extends Model
{
    protected $fillable = [
        'name', 'scope', 'user_id', 'study_type_id', 'modality_id',
        'tecnica', 'body', 'impresion', 'active',
        // Cédula 117, 124, 125 y 120: árbol, frases, publicación del médico, códigos y formulario.
        'folder', 'kind', 'is_public', 'codes', 'form_definition_id',
        // Matriz 2, renglón 63: informe no patológico de un clic.
        'is_normal',
    ];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'is_public' => 'boolean', 'codes' => 'array', 'is_normal' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }
}
