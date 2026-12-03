<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Horario de atención de una unidad en un día de la semana (ISO 1 = lunes … 7 = domingo). */
class BranchHour extends Model
{
    public const WEEKDAYS = [1 => 'lunes', 2 => 'martes', 3 => 'miércoles', 4 => 'jueves', 5 => 'viernes', 6 => 'sábado', 7 => 'domingo'];

    protected $fillable = ['branch_id', 'weekday', 'opens_at', 'closes_at'];

    protected function casts(): array
    {
        return ['weekday' => 'integer'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** «07:00» (la columna TIME puede venir con segundos según el motor). */
    public function opensHm(): string
    {
        return substr((string) $this->opens_at, 0, 5);
    }

    public function closesHm(): string
    {
        return substr((string) $this->closes_at, 0, 5);
    }
}
