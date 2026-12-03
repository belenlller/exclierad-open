<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Laboratorio de patología externo (catálogo). Los envíos lo referencian con restrict. */
class PathologyLab extends Model
{
    protected $fillable = ['name', 'contact_name', 'phone', 'email', 'address', 'turnaround_days', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'turnaround_days' => 'integer'];
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(PathologyShipment::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }
}
