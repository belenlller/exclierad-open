<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Objeto no DICOM llevado al estándar y enviado al PACS (cédula 5). Guarda los metadatos del documento que
 * corresponden a un DocumentEntry de XDS (docs/NO_DICOM_XDS.md): paciente, estudio, tipo, hash, tamaño,
 * fecha y UIDs. Solo altas: una corrección es un objeto nuevo.
 */
class DicomEncapsulation extends Model
{
    protected $fillable = [
        'patient_id', 'study_id', 'clinical_file_id', 'created_by', 'source', 'title', 'mime', 'kind', 'sha256',
        'size_bytes', 'sop_class_uid', 'sop_instance_uid', 'series_instance_uid', 'study_instance_uid',
        'dicom_patient_id', 'accession_number', 'modality', 'status', 'target', 'error', 'sent_at',
    ];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function clinicalFile(): BelongsTo
    {
        return $this->belongsTo(ClinicalFile::class);
    }
}
