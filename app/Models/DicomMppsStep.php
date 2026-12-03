<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Modality Performed Procedure Step recibido por rad:mpps-scp (N-CREATE y sus N-SET). Solo
 * identificadores y tiempos, sin el nombre del paciente. Ver App\Domain\Pacs\Mpps\MppsProcessor.
 */
class DicomMppsStep extends Model
{
    public const IN_PROGRESS = 'IN PROGRESS';
    public const COMPLETED = 'COMPLETED';
    public const DISCONTINUED = 'DISCONTINUED';

    protected $fillable = [
        'sop_instance_uid', 'study_id', 'worklist_entry_id', 'status', 'calling_aet', 'modality',
        'accession_number', 'sps_id', 'study_instance_uid', 'performed_station_aet', 'procedure_description',
        'discontinuation_reason', 'series_count', 'instances_count', 'started_at', 'ended_at',
    ];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    public function isFinal(): bool
    {
        return $this->status !== self::IN_PROGRESS;
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function worklistEntry(): BelongsTo
    {
        return $this->belongsTo(DicomWorklistEntry::class, 'worklist_entry_id');
    }
}
