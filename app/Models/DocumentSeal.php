<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Sello criptográfico de un documento clínico finalizado. Cadena tamper-evident:
 * seal_hash = sha256(content_hash + prev_hash + meta); alterar el documento o
 * cualquier eslabón rompe la verificación.
 */
class DocumentSeal extends Model
{
    protected $fillable = [
        'sealable_type', 'sealable_id', 'algorithm', 'content_hash',
        'prev_hash', 'seal_hash', 'signed_by', 'sealed_at',
    ];

    protected function casts(): array
    {
        return ['sealed_at' => 'datetime'];
    }

    public function sealable(): MorphTo
    {
        return $this->morphTo();
    }

    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }
}
