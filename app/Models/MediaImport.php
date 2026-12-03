<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Carga de estudios previos desde CD/DVD u otro medio (cédula 6). Ver docs/MEDIOS_DISCOS.md. */
class MediaImport extends Model
{
    public const UPLOADING = 'subiendo';

    public const ANALYZED = 'analizada';

    public const SENT = 'enviada';

    public const FAILED = 'error';

    /** Estados con archivos en disco que cuentan para la cuota (UsageLimits). */
    public const OPEN = [self::UPLOADING, self::ANALYZED];

    /** Bytes en disco de las importaciones abiertas: de una persona (o de todas) y sin contar una. */
    public static function openBytes(?int $userId = null, ?int $exceptId = null): int
    {
        return (int) self::query()->whereIn('status', self::OPEN)
            ->when($userId !== null, fn ($q) => $q->where('uploaded_by', $userId))
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            ->sum('bytes');
    }

    protected $fillable = [
        'uuid', 'uploaded_by', 'status', 'source_label', 'files_count', 'bytes', 'has_dicomdir', 'summary',
        'invalid_count', 'patient_id', 'sent_count', 'failed_count', 'target', 'error', 'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'summary' => 'array',
            'has_dicomdir' => 'boolean',
            'sent_at' => 'datetime',
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function workDir(): string
    {
        return trim((string) config('medios.import.dir'), '/').'/'.$this->uuid;
    }
}
