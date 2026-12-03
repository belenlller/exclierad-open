<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Doctor extends Model
{
    use HasFactory;
    use Concerns\HasLegacyData;

    protected $fillable = [
        'name',
        'professional_id',
        'specialty',
        'email', // PA-08: el reporte también se le envía por correo
        'active',
    ];

    protected $casts = [
        'active' => 'boolean',
    ];

    public function referredStudies(): HasMany
    {
        return $this->hasMany(Study::class, 'doctor_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }
}
