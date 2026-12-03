<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Respuesta a un formulario, por estudio. Guarda copia de los campos con que se contestó. */
class FormResponse extends Model
{
    protected $fillable = [
        'form_definition_id', 'study_id', 'study_type_id', 'fields_snapshot', 'data', 'user_id', 'answered_by',
    ];

    protected function casts(): array
    {
        return ['fields_snapshot' => 'array', 'data' => 'array'];
    }

    public function definition(): BelongsTo
    {
        return $this->belongsTo(FormDefinition::class, 'form_definition_id');
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
