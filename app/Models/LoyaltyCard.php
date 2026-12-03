<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Tarjeta de cliente frecuente: de la PERSONA, ligada por expediente (patient_id), una por
 * paciente. El saldo NUNCA se guarda: es la suma de sus movimientos (ver LoyaltyService).
 */
class LoyaltyCard extends Model
{
    protected $fillable = ['patient_id', 'active', 'issued_on', 'origin', 'printed_at', 'printed_by'];

    protected $casts = [
        'active' => 'boolean',
        'issued_on' => 'date',
        'printed_at' => 'datetime',
    ];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(LoyaltyPointMovement::class);
    }

    public function printedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'printed_by');
    }

    /** Saldo derivado: SUM(points) de los movimientos con signo. */
    public function balance(): float
    {
        return round((float) $this->movements()->sum('points'), 2);
    }
}
