<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiRechargePackage extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'description',
        'credits',
        'price_mxn',
        'discount_percent',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'credits' => 'decimal:4',
            'price_mxn' => 'decimal:2',
            'discount_percent' => 'integer',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function recharges(): HasMany
    {
        return $this->hasMany(AiRecharge::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort_order');
    }
}
