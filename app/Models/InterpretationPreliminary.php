<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Texto preliminar de un servicio (PA-14): lo captura el técnico o Recepción, como el «Revisado» del
 * sistema anterior. NO es una interpretación: no se aprueba ni sale en el PDF ni en el portal.
 */
class InterpretationPreliminary extends Model
{
    protected $fillable = ['study_id', 'study_type_id', 'user_id', 'text'];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
