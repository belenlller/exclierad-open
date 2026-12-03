<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Movimiento de puntos CON SIGNO (+ gana / − canje / ± ajuste / reverso). Nunca se edita ni se
 * borra: un error se corrige con un movimiento de reverso (LoyaltyService::reverse).
 */
class LoyaltyPointMovement extends Model
{
    public const TYPE_EARN = 'gana';
    public const TYPE_REDEEM = 'canje';
    public const TYPE_ADJUST = 'ajuste';
    public const TYPE_REVERSAL = 'reverso';

    protected $fillable = [
        'loyalty_card_id', 'type', 'points', 'occurred_on', 'payment_id', 'user_id',
        'concept', 'origin', 'reference', 'reason', 'reverses_id',
    ];

    protected $casts = [
        'points' => 'decimal:2',
        'occurred_on' => 'date',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Los movimientos de puntos no se editan: se reversan.'));
        static::deleting(fn () => throw new LogicException('Los movimientos de puntos no se borran: se reversan.'));
    }

    public function card(): BelongsTo
    {
        return $this->belongsTo(LoyaltyCard::class, 'loyalty_card_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_id');
    }

    public static function typeLabel(string $type): string
    {
        return match ($type) {
            self::TYPE_EARN => 'Ganó',
            self::TYPE_REDEEM => 'Canjeó',
            self::TYPE_ADJUST => 'Ajuste',
            self::TYPE_REVERSAL => 'Reverso',
            default => $type,
        };
    }
}
