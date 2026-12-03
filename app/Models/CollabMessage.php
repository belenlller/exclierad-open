<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Mensaje de texto o nota de voz de una sesión de colaboración (cédula 63 y 64). */
class CollabMessage extends Model
{
    protected $fillable = ['collab_session_id', 'user_id', 'type', 'body', 'audio_path', 'audio_mime', 'audio_bytes', 'duration_ms'];

    protected $hidden = ['audio_path'];

    public function session(): BelongsTo
    {
        return $this->belongsTo(CollabSession::class, 'collab_session_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
