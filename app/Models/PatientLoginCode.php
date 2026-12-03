<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Código OTP de un solo uso para login/verificación passwordless por canal.
 */
class PatientLoginCode extends Model
{
    protected $fillable = [
        'channel_type', 'channel_value', 'code_hash',
        'patient_user_id', 'attempts', 'expires_at', 'used_at',
    ];
    protected $casts = ['expires_at' => 'datetime', 'used_at' => 'datetime'];

    public function isUsable(): bool
    {
        return $this->used_at === null && $this->expires_at->isFuture() && $this->attempts < 5;
    }
}
