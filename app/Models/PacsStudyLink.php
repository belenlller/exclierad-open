<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Liga un estudio del PACS con un estudio de la app (`auto` lo decidió el comando; `confirmed`, una persona). */
class PacsStudyLink extends Model
{
    public const AUTO = 'auto';

    public const CONFIRMED = 'confirmed';

    protected $fillable = ['pacs_study_id', 'study_id', 'matched_by', 'status', 'linked_by'];

    protected static function booted(): void
    {
        // La sede de un StudyInstanceUID sale de sus ligas: se olvida la memorizada (ImagingScope).
        $forget = fn (PacsStudyLink $link) => \App\Support\ImagingScope::forgetUid(
            PacsStudy::whereKey($link->pacs_study_id)->value('study_instance_uid'));
        static::created($forget);
        static::deleted($forget);
        static::updated(fn (PacsStudyLink $link) => $link->wasChanged(['pacs_study_id', 'study_id'])
            ? \App\Support\ImagingScope::forgetUid(
                PacsStudy::whereKey($link->pacs_study_id)->value('study_instance_uid'),
                PacsStudy::whereKey($link->getOriginal('pacs_study_id'))->value('study_instance_uid'))
            : null);
    }

    public function pacsStudy(): BelongsTo
    {
        return $this->belongsTo(PacsStudy::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function linker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'linked_by');
    }
}
