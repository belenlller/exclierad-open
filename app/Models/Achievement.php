<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

// Catálogo de logros / anti-logros (Hospital Escuela, Fase 3).
class Achievement extends Model
{
    protected $fillable = [
        'key', 'name', 'description', 'kind', 'category', 'icon', 'tier',
        'points', 'metric', 'op', 'threshold', 'sort', 'active',
    ];

    protected $casts = [
        'active' => 'boolean',
        'points' => 'integer',
        'threshold' => 'integer',
    ];

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_achievements')
            ->withPivot('unlocked_at', 'meta')->withTimestamps();
    }
}
