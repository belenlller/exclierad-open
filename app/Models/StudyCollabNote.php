<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Nota de colaboración sobre un estudio (cédula 68). Solo altas: una nota no se edita ni se borra.
 * Matriz 2, renglón 22: una nota interna solo la ven y la escriben los médicos radiólogos.
 */
class StudyCollabNote extends Model
{
    /** Roles de médico radiólogo (los que leen e interpretan); el administrador no es lector. */
    public const RADIOLOGIST_ROLES = [
        \App\Enums\UserRole::MEDICO, \App\Enums\UserRole::DOCTOR_EXTERNO,
        \App\Enums\UserRole::RADIOLOGO_MAESTRO, \App\Enums\UserRole::RADIOLOGO_RESIDENTE,
    ];

    protected $fillable = ['study_id', 'user_id', 'body', 'internal'];

    protected $casts = ['internal' => 'boolean'];

    public static function seesInternal(?User $user): bool
    {
        return $user !== null && in_array($user->role, self::RADIOLOGIST_ROLES, true);
    }

    /** Solo las que este usuario puede ver. */
    public function scopeVisibleTo(\Illuminate\Database\Eloquent\Builder $query, ?User $user): \Illuminate\Database\Eloquent\Builder
    {
        return self::seesInternal($user) ? $query : $query->where('internal', false);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
