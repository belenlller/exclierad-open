<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Renglón de medicamento del Kárdex de Enfermería (MAR). */
class NursingKardexMed extends Model
{
    protected $fillable = [
        'nursing_kardex_id', 'administered_on', 'medication', 'dose', 'frequency', 'route',
        'schedule', 'shift_morning', 'shift_evening', 'shift_night', 'observations', 'suspended', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'administered_on' => 'date',
            'suspended' => 'boolean',
            'shift_morning' => 'boolean',
            'shift_evening' => 'boolean',
            'shift_night' => 'boolean',
        ];
    }

    public function kardex(): BelongsTo
    {
        return $this->belongsTo(NursingKardex::class, 'nursing_kardex_id');
    }
}
