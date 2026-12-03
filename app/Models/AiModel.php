<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiModel extends Model
{
    protected $fillable = [
        'ai_provider_id',
        'slug',
        'model_string',
        'display_name',
        'provider_input_price',
        'provider_output_price',
        'credits_per_1k_input',
        'credits_per_1k_output',
        'supports_vision',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'provider_input_price' => 'decimal:4',
            'provider_output_price' => 'decimal:4',
            'credits_per_1k_input' => 'decimal:4',
            'credits_per_1k_output' => 'decimal:4',
            'supports_vision' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(AiProvider::class, 'ai_provider_id');
    }

    public function usageLogs(): HasMany
    {
        return $this->hasMany(AiUsageLog::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    // --- Cálculo de créditos y costo (idéntico a Exclie) ---

    public function creditsForInput(int $tokens): float
    {
        return ($tokens / 1000) * (float) $this->credits_per_1k_input;
    }

    public function creditsForOutput(int $tokens): float
    {
        return ($tokens / 1000) * (float) $this->credits_per_1k_output;
    }

    public function costUsd(int $inputTokens, int $outputTokens): float
    {
        return ($inputTokens / 1_000_000) * (float) $this->provider_input_price
             + ($outputTokens / 1_000_000) * (float) $this->provider_output_price;
    }
}
