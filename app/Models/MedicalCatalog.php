<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Catálogo de diagnósticos: CIE-10, CIE-11 y PERSONAL (ad-hoc del médico). */
class MedicalCatalog extends Model
{
    protected $fillable = ['code', 'description', 'type', 'user_id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeOfType(Builder $q, string $type): Builder
    {
        return $q->where('type', $type);
    }

    public function scopeOfficial(Builder $q): Builder
    {
        return $q->whereIn('type', ['CIE10', 'CIE11']);
    }

    /** CIE-10/11 oficiales + los personales del médico (para validar diagnósticos del dictado). */
    public function scopeOfficialOrOwn(Builder $q, ?int $userId): Builder
    {
        return $q->where(function ($w) use ($userId) {
            $w->whereIn('type', ['CIE10', 'CIE11'])
                ->orWhere(fn ($p) => $p->where('type', 'PERSONAL')->where('user_id', $userId));
        });
    }
}
