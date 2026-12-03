<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lectura de un médico en la doble lectura (cédula 127). Ver App\Domain\Informes\DoubleReading. */
class InterpretationReading extends Model
{
    protected $fillable = [
        'study_id', 'study_type_id', 'user_id', 'round', 'category', 'note', 'validates_reading_id', 'is_current',
    ];

    protected function casts(): array
    {
        return ['is_current' => 'boolean', 'round' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }
}
