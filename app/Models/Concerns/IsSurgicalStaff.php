<?php

namespace App\Models\Concerns;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Comportamiento común de los catálogos de personal quirúrgico (cirujanos, anestesiólogos,
 * enfermeras). Tablas separadas, esquema y lógica compartidos.
 */
trait IsSurgicalStaff
{
    public function initializeIsSurgicalStaff(): void
    {
        $this->mergeFillable([
            'user_id', 'branch_id', 'name', 'professional_id', 'specialty', 'active',
        ]);
        $this->mergeCasts(['active' => 'boolean']);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function scopeActive($query)
    {
        return $query->where('active', true);
    }
}
