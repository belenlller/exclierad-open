<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeeRule extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'study_type_id',
        'payer_id',
        'calculation_type',
        'value',
        'applies_to',
        'requires_material',
        'active',
    ];

    protected $casts = [
        'value' => 'decimal:2',
        'requires_material' => 'boolean',
        'active' => 'boolean',
    ];

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(Payer::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }
}
