<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Registro de anestesia (NOM-006): pre / trans / post + Aldrete. Uno por estudio. */
class AnesthesiaRecord extends Model
{
    protected $fillable = [
        'study_id', 'anesthesiologist_id', 'asa', 'mallampati', 'fasting_hours',
        'pre_assessment', 'trans_events', 'aldrete', 'aldrete_total',
        'discharge_fit', 'post_notes', 'finalized_at', 'approved_by',
    ];

    protected function casts(): array
    {
        return [
            'trans_events' => 'array',
            'aldrete' => 'array',
            'discharge_fit' => 'boolean',
            'finalized_at' => 'datetime',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function anesthesiologist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anesthesiologist_id');
    }

    /** Usuario que APROBÓ/validó (puede diferir del autor). */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
