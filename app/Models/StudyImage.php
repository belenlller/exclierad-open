<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Carga de imágenes DICOM de un estudio (un ZIP → PNGs derivados para visor + MedGemma).
 */
class StudyImage extends Model
{
    protected $fillable = [
        'study_id',
        'status',
        'upload_uuid',
        'total_chunks',
        'uploaded_chunks',
        'size_bytes',
        'original_name',
        'error_message',
        'modality',
        'disk',
        'zip_path',
        'pacs_url',
        'png_paths',
        'image_count',
        'uploaded_by',
    ];

    protected $casts = [
        'png_paths' => 'array',
    ];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    /** URLs de los PNG servidas por una ruta propia (stream desde el disco; sirve para gcs y local). */
    public function pngUrls(): array
    {
        $urls = [];
        foreach (array_keys($this->png_paths ?? []) as $idx) {
            $urls[] = route('studies.dicom-image', ['studyImage' => $this->id, 'idx' => $idx]);
        }

        return $urls;
    }
}
