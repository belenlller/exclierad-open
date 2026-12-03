<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Vocabulario definido por el usuario para los campos de selección del generador de formularios. */
class FormVocabulary extends Model
{
    protected $fillable = ['name', 'coding_scheme', 'items', 'created_by'];

    protected function casts(): array
    {
        return ['items' => 'array'];
    }
}
