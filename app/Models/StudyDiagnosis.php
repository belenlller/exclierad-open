<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Diagnóstico codificado del procedimiento (patrón Exclie: código+título). */
class StudyDiagnosis extends Model
{
    public const KINDS = [
        'preoperatorio' => 'Preoperatorio',
        'postoperatorio' => 'Postoperatorio',
        'principal' => 'Principal',
    ];

    protected $fillable = [
        'study_id', 'cie_code', 'cie_title', 'kind', 'is_primary', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }
}
