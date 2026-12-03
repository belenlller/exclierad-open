<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Procedimiento programado publicado en la Modality Worklist (un estudio y una modalidad). La verdad del
 * estudio sigue siendo `studies.status`; aquí vive solo lo DICOM: archivo, AccessionNumber, UID y el paso
 * del MPPS. Ver App\Domain\Pacs\Worklist\WorklistPublisher.
 */
class DicomWorklistEntry extends Model
{
    public const SCHEDULED = 'scheduled';
    public const IN_PROGRESS = 'in_progress';
    public const COMPLETED = 'completed';
    public const DISCONTINUED = 'discontinued';
    public const REMOVED = 'removed';
    public const ERROR = 'error';

    /** Estados en los que el archivo está en la worklist. */
    public const PUBLISHED_STATES = [self::SCHEDULED, self::IN_PROGRESS, self::DISCONTINUED, self::ERROR];

    protected $fillable = [
        'study_id', 'modality_code', 'dicom_modality', 'mwl_aet', 'station_aets', 'accession_number',
        'requested_procedure_id', 'sps_id', 'study_instance_uid', 'file_name', 'content_hash', 'status',
        'status_reason', 'published_at', 'removed_at',
    ];

    protected function casts(): array
    {
        return ['published_at' => 'datetime', 'removed_at' => 'datetime'];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function mppsSteps(): HasMany
    {
        return $this->hasMany(DicomMppsStep::class, 'worklist_entry_id');
    }

    public function scopePublished(Builder $q): Builder
    {
        return $q->whereIn('status', self::PUBLISHED_STATES);
    }
}
