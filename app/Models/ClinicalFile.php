<?php

namespace App\Models;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** Adjunto del expediente: resultado de laboratorio, imagen u otro documento. */
class ClinicalFile extends Model
{
    /** Orden con la que llega el paciente (orden médica, pase de aseguradora, envío de otro médico). */
    public const KIND_SOLICITUD = 'solicitud';

    public const KINDS = [
        'laboratorio' => 'Laboratorio',
        'imagen' => 'Imagen',
        'otro' => 'Otro documento',
        // Biopsias: reporte histopatológico del laboratorio de patología.
        'patologia' => 'Reporte de patología',
        self::KIND_SOLICITUD => 'Orden de solicitud',
    ];

    protected $fillable = [
        'patient_id', 'study_id', 'uploaded_by', 'kind', 'title',
        'file_path', 'mime', 'size',
    ];

    /** Disco donde vive el archivo. NULL = el de adjuntos (filesystems.uploads_disk). */
    public function storageDisk(): Filesystem
    {
        return Storage::disk($this->disk ?: config('filesystems.uploads_disk'));
    }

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
}
