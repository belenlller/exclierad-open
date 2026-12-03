<?php

namespace App\Domain\Media\Disc;

use App\Models\DiscJob;
use Illuminate\Support\Facades\File;

/**
 * Sin robot (numeral 53): la imagen ISO queda para descargarla desde la estación de interpretación y
 * grabarla con el sistema operativo (Windows: clic derecho, «Grabar imagen de disco»; macOS: Finder).
 */
class DownloadPublisher implements DiscPublisher
{
    public function name(): string
    {
        return 'descarga';
    }

    public function wantsIso(): bool
    {
        return true;
    }

    public function submit(DiscJob $job, array $built): string
    {
        File::deleteDirectory($built['staging']); // la ISO ya lo contiene todo

        return DiscJob::READY;
    }

    public function poll(DiscJob $job): ?array
    {
        return null;
    }
}
