<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Quién tiene abierto un estudio y dónde (matriz 2, renglón 12). Solo avisa; nunca bloquea. */
class StudyPresence extends Model
{
    public $timestamps = false;

    protected $fillable = ['study_id', 'user_id', 'context', 'opened_at', 'last_seen_at'];

    protected $casts = ['opened_at' => 'datetime', 'last_seen_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
