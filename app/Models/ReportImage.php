<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Imagen clave insertada en un informe (matriz 2, renglón 60). Pertenece a un estudio; el informe
 * guarda solo su enlace (/informes/imagenes/{id}) y la impresión la resuelve contra el estudio.
 */
class ReportImage extends Model
{
    protected $fillable = ['study_id', 'user_id', 'disk', 'path', 'mime', 'size_bytes', 'sha256', 'width', 'height', 'alt', 'source'];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    /** Enlace relativo que va dentro del HTML del informe. */
    public function src(): string
    {
        return '/informes/imagenes/'.$this->id;
    }

    public function contents(): ?string
    {
        $disk = Storage::disk($this->disk);

        return $disk->exists($this->path) ? $disk->get($this->path) : null;
    }

    /** @return array{id: int, src: string, alt: ?string, width: int, height: int} */
    public function toEditor(): array
    {
        return ['id' => $this->id, 'src' => $this->src(), 'alt' => $this->alt, 'width' => $this->width, 'height' => $this->height];
    }
}
