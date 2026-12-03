<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Trabajo de grabado de disco DICOM (cédula 47-53). Ver docs/MEDIOS_DISCOS.md. */
class DiscJob extends Model
{
    public const PENDING = 'pendiente';

    public const BUILDING = 'armando';

    public const READY = 'lista';

    public const AT_ROBOT = 'en_robot';

    public const BURNED = 'grabada';

    public const FAILED = 'error';

    public const LABELS = [
        self::PENDING => 'En cola',
        self::BUILDING => 'Armando disco',
        self::READY => 'Lista para grabar',
        self::AT_ROBOT => 'En el robot',
        self::BURNED => 'Grabada',
        self::FAILED => 'Error',
    ];

    protected $fillable = [
        'uuid', 'patient_id', 'requested_by', 'status', 'publisher', 'copies', 'pacs_study_ids', 'report_study_ids',
        'volume_label', 'iso_path', 'size_bytes', 'instances_count', 'reports_count', 'robot_job', 'error',
        'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'pacs_study_ids' => 'array',
            'report_study_ids' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** Carpeta de trabajo relativa al disco de medios. */
    public function workDir(): string
    {
        return trim((string) config('medios.disc.dir'), '/').'/'.$this->uuid;
    }
}
