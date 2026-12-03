<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Borrador de formulario (autoguardado transversal). Uno por (usuario, form_key).
 * El payload es el estado crudo del form en JSON; lo interpreta el front.
 */
class FormDraft extends Model
{
    use HasFactory;

    protected $fillable = ['user_id', 'form_key', 'payload'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
