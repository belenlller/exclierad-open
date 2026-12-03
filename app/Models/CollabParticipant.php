<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Invitado (o anfitrión) de una sesión de colaboración, con su bitácora de entradas. */
class CollabParticipant extends Model
{
    protected $fillable = ['collab_session_id', 'user_id', 'invited_by', 'invited_at', 'first_joined_at', 'last_joined_at', 'last_left_at', 'join_count'];

    protected $casts = ['invited_at' => 'datetime', 'first_joined_at' => 'datetime', 'last_joined_at' => 'datetime', 'last_left_at' => 'datetime'];

    public function session(): BelongsTo
    {
        return $this->belongsTo(CollabSession::class, 'collab_session_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
