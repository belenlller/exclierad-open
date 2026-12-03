<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Hemodiálisis: sillón o cama con su máquina. Unidad de capacidad de cada turno: en un turno, un
 * puesto atiende a un solo paciente. No se borra: se desactiva.
 */
class DialysisStation extends Model
{
    public const KINDS = [
        'sillon' => 'Sillón',
        'cama' => 'Cama',
    ];

    protected $fillable = ['branch_id', 'name', 'kind', 'machine', 'active', 'sort_order'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(DialysisSession::class, 'station_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    /** Puestos dentro del alcance de unidad del usuario (null = todas). */
    public function scopeInBranch(Builder $query, ?int $branchId): Builder
    {
        return $branchId === null ? $query : $query->where('branch_id', $branchId);
    }
}
