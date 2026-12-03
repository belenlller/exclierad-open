<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Bitácora de cambios en cobros. APPEND-ONLY: una fila por campo cambiado (valor anterior y nuevo,
 * quién, cuándo, por qué). Editar o borrar una fila revienta: lo que se corrige es el cobro, con
 * una fila nueva aquí.
 */
class PaymentChangeLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'payment_id', 'user_id', 'cash_cut_id', 'field', 'old_value', 'new_value',
        'reason', 'after_close', 'ip_address',
    ];

    protected $casts = [
        'after_close' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('La bitácora de cobros es append-only: no se edita.'));
        static::deleting(fn () => throw new LogicException('La bitácora de cobros es append-only: no se borra.'));
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
