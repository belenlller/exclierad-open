<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Formulario hecho en el generador: cuestionario de paciente o plantilla estructurada por examen. */
class FormDefinition extends Model
{
    // Matriz 2, renglón 68: «campos» son campos libres del RIS que el administrador nombra a su gusto y
    // el personal llena en cada estudio.
    public const PURPOSES = ['cuestionario' => 'Cuestionario de paciente', 'estructurada' => 'Plantilla estructurada', 'campos' => 'Campos libres del RIS'];

    protected $fillable = ['name', 'purpose', 'study_type_id', 'fields', 'active', 'created_by'];

    protected function casts(): array
    {
        return ['fields' => 'array', 'active' => 'boolean'];
    }

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }
}
