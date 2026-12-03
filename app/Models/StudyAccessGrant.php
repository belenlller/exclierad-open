<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Acceso temporal a un estudio para otra cuenta (matriz 2, renglón 15). Vigente mientras no venza ni se
 * revoque; solo agrega visibilidad (ver el estudio y sus imágenes), nunca edición ni firma.
 */
class StudyAccessGrant extends Model
{
    protected $fillable = ['study_id', 'user_id', 'granted_by', 'reason', 'expires_at', 'revoked_at', 'revoked_by'];

    protected $casts = ['expires_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function grantor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }

    /** ¿Tiene esa cuenta un acceso vigente a ese estudio? */
    public static function allows(?User $user, ?Study $study): bool
    {
        // Sin id (modelo sin guardar) no hay acceso que buscar.
        return $user?->id !== null && $study?->id !== null && $user->active !== false
            && self::active()->where('user_id', $user->id)->where('study_id', $study->id)->exists();
    }

    /** ¿Tiene esa cuenta un acceso vigente a algún estudio con ese StudyInstanceUID? */
    public static function allowsUid(?User $user, string $uid): bool
    {
        if ($user?->id === null || $uid === '' || $user->active === false) {
            return false;
        }
        $studyIds = self::active()->where('user_id', $user->id)->pluck('study_id');

        return $studyIds->isNotEmpty() && Study::withPacsUid($uid)->whereIn('studies.id', $studyIds)->exists();
    }
}
