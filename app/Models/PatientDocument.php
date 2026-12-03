<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Documento del paciente (matriz 2, renglones 24, 61 y 62): histórico o digitalizado, ligado al
 * paciente y, si aplica, a un estudio y a su informe. Solo altas: el original no se edita.
 */
class PatientDocument extends Model
{
    protected $fillable = [
        'patient_id', 'study_id', 'uploaded_by', 'title', 'format', 'mime', 'disk', 'path', 'size_bytes', 'sha256',
        'original_name', 'attachment_path', 'source_patient_info', 'cda_header', 'document_date', 'linked_to_report',
    ];

    protected $casts = [
        'source_patient_info' => 'array',
        'cda_header' => 'array',
        'document_date' => 'date',
        'linked_to_report' => 'boolean',
    ];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function contents(): ?string
    {
        $disk = Storage::disk($this->disk);

        return $disk->exists($this->path) ? $disk->get($this->path) : null;
    }

    public function attachmentContents(): ?string
    {
        if (! $this->attachment_path) {
            return null;
        }
        $disk = Storage::disk($this->disk);

        return $disk->exists($this->attachment_path) ? $disk->get($this->attachment_path) : null;
    }

    public function toPanel(): array
    {
        return [
            'id' => $this->id, 'title' => $this->title, 'format' => $this->format,
            'format_label' => \App\Domain\Informes\Documents\PatientDocuments::FORMATS[$this->format] ?? $this->format,
            'study_id' => $this->study_id, 'linked_to_report' => $this->linked_to_report,
            'document_date' => $this->document_date?->toDateString(), 'uploaded_at' => $this->created_at?->toIso8601String(),
            'uploaded_by' => $this->uploader?->name, 'size_bytes' => $this->size_bytes, 'has_attachment' => (bool) $this->attachment_path,
            'source_patient_info' => $this->source_patient_info ?? [], 'cda_header' => $this->cda_header,
        ];
    }
}
