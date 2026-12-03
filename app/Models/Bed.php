<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Cama (recuperación/observación/quirófano) por sucursal. */
class Bed extends Model
{
    public const AREAS = [
        'recuperacion' => 'Recuperación',
        'observacion' => 'Observación',
        'quirofano' => 'Quirófano',
    ];

    public const STATUSES = [
        'disponible' => 'Disponible',
        'ocupada' => 'Ocupada',
        'limpieza' => 'Limpieza',
        'mantenimiento' => 'Mantenimiento',
    ];

    protected $fillable = ['branch_id', 'name', 'area', 'status', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(BedAssignment::class);
    }

    /** Asignación vigente (paciente actualmente en la cama). */
    public function currentAssignment(): HasOne
    {
        return $this->hasOne(BedAssignment::class)->whereNull('released_at')->latestOfMany('assigned_at');
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('active', true);
    }
}
