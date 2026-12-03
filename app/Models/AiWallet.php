<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiWallet extends Model
{
    protected $fillable = [
        'branch_id',
        'balance',
        'grace_limit',
    ];

    protected function casts(): array
    {
        return [
            'balance' => 'decimal:4',
            'grace_limit' => 'decimal:4',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(AiWalletTransaction::class);
    }

    /** Hay saldo mientras el balance esté por encima del tope (grace_limit). */
    public function hasBalance(): bool
    {
        return (float) $this->balance > (float) $this->grace_limit;
    }
}
