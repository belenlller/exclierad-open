<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Quirófano (sala de operaciones) — catálogo y recurso de la AgendaQX.
 */
class OperatingRoom extends Model
{
    /** Semáforo de sala (control transoperatorio). */
    public const STATUSES = ['disponible', 'en_uso', 'limpieza', 'mantenimiento'];

    protected $fillable = [
        'branch_id', 'name', 'code', 'status', 'color', 'sort_order', 'active', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'active' => 'boolean',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function surgeries(): HasMany
    {
        return $this->hasMany(Surgery::class);
    }

    public function scopeActive($query)
    {
        return $query->where('active', true);
    }
}
