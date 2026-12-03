<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Sesión de colaboración en tiempo real sobre un estudio (docs/COLABORACION.md). La abre un anfitrión, que invita
 * a otros usuarios y decide si actúan todos (`all`) o solo él (`host`).
 */
class CollabSession extends Model
{
    public const MODE_ALL = 'all';

    public const MODE_HOST = 'host';

    protected $fillable = ['uuid', 'study_id', 'study_image_id', 'study_instance_uid', 'host_user_id', 'mode', 'status', 'started_at', 'ended_at'];

    protected $casts = ['started_at' => 'datetime', 'ended_at' => 'datetime'];

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function studyImage(): BelongsTo
    {
        return $this->belongsTo(StudyImage::class);
    }

    public function host(): BelongsTo
    {
        return $this->belongsTo(User::class, 'host_user_id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(CollabParticipant::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(CollabMessage::class);
    }

    /** Activa y dentro de su vigencia (config colaboracion.session_hours). */
    public function isActive(): bool
    {
        return $this->status === 'active'
            && $this->started_at !== null
            && $this->started_at->gt(now()->subHours(max(1, (int) config('colaboracion.session_hours', 12))));
    }

    public function isHost(User $user): bool
    {
        return (int) $this->host_user_id === (int) $user->id;
    }

    public function participantFor(User $user): ?CollabParticipant
    {
        return $this->participants()->where('user_id', $user->id)->first();
    }

    /** ¿Puede publicar cambios del visor? En modo `host`, solo el anfitrión. */
    public function canAct(User $user): bool
    {
        return $this->mode === self::MODE_ALL || $this->isHost($user);
    }

    public function channelName(): string
    {
        return 'collab.'.$this->uuid;
    }
}
