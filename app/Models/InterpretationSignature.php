<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Firma de elaboración o de revisión de una versión del informe (matriz 2, renglón 60). Solo altas:
 * no se edita ni se borra; corregir el informe crea otra versión que pide sus propias firmas.
 */
class InterpretationSignature extends Model
{
    protected $fillable = ['interpretation_id', 'user_id', 'level', 'content_sha256', 'signed_at'];

    protected $casts = ['signed_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function interpretation(): BelongsTo
    {
        return $this->belongsTo(Interpretation::class);
    }
}
