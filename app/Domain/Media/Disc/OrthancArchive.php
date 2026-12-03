<?php

namespace App\Domain\Media\Disc;

use App\Domain\Pacs\PacsEndpoint;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Baja de Orthanc los archivos DICOM de un estudio (ZIP de `/studies/{id}/archive`). Solo GET, con el mismo
 * usuario de solo lectura del proxy y del ligado: grabar un disco no escribe nada en el PACS.
 */
class OrthancArchive
{
    public function configured(): bool
    {
        return PacsEndpoint::configured();
    }

    public function download(string $orthancId, string $zipPath): void
    {
        if (! preg_match('/^[0-9a-f]{8}(-[0-9a-f]{8}){4}$/', $orthancId)) {
            throw new RuntimeException('ID de Orthanc inválido.');
        }
        if (! $this->configured()) {
            throw new RuntimeException('El PACS no está configurado.');
        }
        $resp = Http::withBasicAuth((string) config('services.pacs.user'), (string) config('services.pacs.password'))
            ->timeout(900)->connectTimeout(5)
            ->sink($zipPath)
            ->get(rtrim((string) config('services.pacs.base_url'), '/')."/studies/{$orthancId}/archive");
        if (! $resp->successful()) {
            @unlink($zipPath);
            throw new RuntimeException("Orthanc respondió {$resp->status()} al bajar el estudio.");
        }
        // Con un cliente simulado el cuerpo no pasa por el sink: se escribe aquí.
        clearstatcache(true, $zipPath);
        if (! is_file($zipPath) || filesize($zipPath) === 0) {
            file_put_contents($zipPath, $resp->body());
        }
    }
}
