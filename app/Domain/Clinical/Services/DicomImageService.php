<?php

namespace App\Domain\Clinical\Services;

use App\Models\Study;
use App\Models\StudyImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * DICOM (decisión de producto): ZIP DICOM (hasta 2 GB) → GCS + PNG de cortes representativos (dcm2pnm/DCMTK)
 * para el visor y MedGemma. Cloud Run topa en ~32 MB por petición, así que la subida es POR PARTES:
 * el navegador parte el ZIP en chunks, cada chunk se guarda en GCS y al completar se ensamblan con
 * `compose` (server-side, sin cargar todo en RAM). El ZIP final se lee por gcsfuse para sacar los PNG.
 */
class DicomImageService
{
    private const MAX_SLICES = 24;

    public const CHUNK_SIZE = 8388608;      // 8 MB por chunk (bajo el tope de 32 MB de Cloud Run)
    public const MAX_BYTES = 2147483648;    // 2 GB

    // ── Subida directa (archivos chicos < 32 MB, fallback) ───────────────────────
    public function storeZip(Study $study, UploadedFile $zip, ?int $userId = null): StudyImage
    {
        $disk = (string) config('filesystems.uploads_disk', 'local');
        $uuid = (string) Str::uuid();
        $base = "studies/{$study->id}/dicom/{$uuid}";

        $zipPath = "{$base}/original.zip";
        Storage::disk($disk)->put($zipPath, (string) file_get_contents($zip->getRealPath()));

        $img = StudyImage::create([
            'study_id' => $study->id,
            'status' => 'processing',
            'disk' => $disk,
            'zip_path' => $zipPath,
            'original_name' => $zip->getClientOriginalName(),
            'size_bytes' => $zip->getSize(),
            'uploaded_by' => $userId,
        ]);

        // Procesar desde el ZIP local subido (no necesita gcsfuse para el caso chico).
        [$pngPaths, $modality] = $this->derivePngsFromLocalZip($zip->getRealPath(), $disk, $base);
        $img->update([
            'status' => 'ready',
            'png_paths' => $pngPaths,
            'image_count' => count($pngPaths),
            'modality' => $modality,
        ]);

        return $img->fresh();
    }

    // ── Subida por partes (chunked) para DICOM grandes ──────────────────────────
    public function initUpload(Study $study, string $originalName, int $sizeBytes, int $totalChunks, ?int $userId = null): StudyImage
    {
        $disk = (string) config('filesystems.uploads_disk', 'local');

        return StudyImage::create([
            'study_id' => $study->id,
            'status' => 'uploading',
            'upload_uuid' => (string) Str::uuid(),
            'total_chunks' => $totalChunks,
            'uploaded_chunks' => 0,
            'size_bytes' => $sizeBytes,
            'original_name' => $originalName,
            'disk' => $disk,
            'uploaded_by' => $userId,
        ]);
    }

    public function receiveChunk(StudyImage $img, int $chunkIndex, UploadedFile $chunk): int
    {
        $disk = $img->disk;
        $part = $this->tmpPrefix($img)."/{$chunkIndex}.part";
        Storage::disk($disk)->put($part, (string) file_get_contents($chunk->getRealPath()));

        // Contar partes presentes (idempotente ante reintentos).
        $count = count(Storage::disk($disk)->files($this->tmpPrefix($img)));
        $img->update(['status' => 'uploading', 'uploaded_chunks' => $count]);

        return $count;
    }

    public function completeUpload(StudyImage $img): StudyImage
    {
        $disk = $img->disk;
        $base = "studies/{$img->study_id}/dicom/{$img->upload_uuid}";
        $zipPath = "{$base}/original.zip";
        $img->update(['status' => 'processing']);

        $out = null;
        try {
            // 1. Reensamblar: descargar los chunks por STREAM y concatenarlos a un ZIP local.
            //    (sin compose ni gcsfuse: el driver gcs es spatie/laravel-google-cloud-storage).
            $tmpZip = sys_get_temp_dir().'/dicomzip_'.$img->upload_uuid.'.zip';
            $out = fopen($tmpZip, 'wb');
            for ($i = 0; $i < (int) $img->total_chunks; $i++) {
                $part = $this->tmpPrefix($img)."/{$i}.part";
                if (Storage::disk($disk)->exists($part)) {
                    $in = Storage::disk($disk)->readStream($part);
                    if (is_resource($in)) {
                        stream_copy_to_stream($in, $out);
                        fclose($in);
                    }
                }
            }
            fclose($out);
            $out = null;

            // 2. Subir el ZIP final al disco por STREAM (no se carga entero en memoria).
            $zin = fopen($tmpZip, 'rb');
            Storage::disk($disk)->writeStream($zipPath, $zin);
            if (is_resource($zin)) {
                fclose($zin);
            }

            // Verificar que el objeto realmente quedó (con throw=false un fallo era silencioso).
            if (! Storage::disk($disk)->exists($zipPath)) {
                throw new \RuntimeException("El ZIP no se persistió en {$disk}:{$zipPath}.");
            }

            // 3. Derivar los PNG del ZIP local.
            [$pngPaths, $modality] = $this->extractSlices($tmpZip, $disk, $base);
            @unlink($tmpZip);

            $img->update([
                'status' => 'ready',
                'zip_path' => $zipPath,
                'png_paths' => $pngPaths,
                'image_count' => count($pngPaths),
                'modality' => $modality,
            ]);

            $this->cleanupChunks($disk, $this->tmpPrefix($img));
        } catch (\Throwable $e) {
            if (is_resource($out)) {
                fclose($out);
            }
            $img->update(['status' => 'error', 'error_message' => mb_substr($e->getMessage(), 0, 1000)]);
            Log::error('DICOM complete failed', ['upload_uuid' => $img->upload_uuid, 'error' => $e->getMessage()]);
            throw $e;
        }

        return $img->fresh();
    }

    private function tmpPrefix(StudyImage $img): string
    {
        return "dicom-tmp/{$img->upload_uuid}";
    }

    private function derivePngsFromLocalZip(string $localZip, string $disk, string $base): array
    {
        if (! is_file($localZip)) {
            return [[], null];
        }

        return $this->extractSlices($localZip, $disk, $base);
    }

    /** Núcleo: abre el ZIP, muestrea cortes DICOM, dcm2pnm → PNG → disco. */
    private function extractSlices(string $localZip, string $disk, string $base): array
    {
        $tmp = sys_get_temp_dir().'/dicomproc_'.uniqid();
        @mkdir($tmp, 0775, true);
        $pngPaths = [];
        $modality = null;

        $za = new \ZipArchive;
        if ($za->open($localZip) === true) {
            $entries = [];
            for ($i = 0; $i < $za->numFiles; $i++) {
                $name = strtolower((string) $za->getNameIndex($i));
                if ($name === '' || str_ends_with($name, '/')) {
                    continue;
                }
                $bn = basename($name);
                if (str_ends_with($name, '.dcm') || str_ends_with($name, '.dicom') || ! str_contains($bn, '.')) {
                    $entries[] = $i;
                }
            }
            $entries = $this->sampleSlices($entries, self::MAX_SLICES);

            // Una entrada forjada puede declarar poco y descomprimir gigas: se lee con tope (bytes reales) y la que lo
            // pasa no se muestrea (revisión de seguridad 2.0, P1).
            $maxEntry = LocalDicomService::maxEntryBytes();
            foreach ($entries as $k => $idx) {
                $data = $za->getFromIndex($idx, $maxEntry + 1);
                if ($data === false || strlen($data) > $maxEntry) {
                    continue;
                }
                $localDcm = "{$tmp}/s_{$k}.dcm";
                file_put_contents($localDcm, $data);
                if ($modality === null) {
                    $modality = $this->readModality($localDcm);
                }
                $localPng = "{$tmp}/s_{$k}.png";
                if ($this->dcmToPng($localDcm, $localPng)) {
                    $storePath = "{$base}/png/slice_{$k}.png";
                    Storage::disk($disk)->put($storePath, (string) file_get_contents($localPng));
                    $pngPaths[] = $storePath;
                }
                @unlink($localDcm);
                @unlink($localPng);
            }
            $za->close();
        }

        $this->rrmdir($tmp);

        return [$pngPaths, $modality];
    }

    private function cleanupChunks(string $disk, string $tmpPrefix): void
    {
        try {
            Storage::disk($disk)->deleteDirectory($tmpPrefix);
        } catch (\Throwable $e) {
        }
    }

    private function sampleSlices(array $items, int $max): array
    {
        $n = count($items);
        if ($n <= $max) {
            return array_values($items);
        }
        $step = $n / $max;
        $out = [];
        for ($i = 0; $i < $max; $i++) {
            $out[] = $items[(int) floor($i * $step)];
        }

        return $out;
    }

    private function readModality(string $dcm): ?string
    {
        $out = @shell_exec('dcmdump +P "0008,0060" '.escapeshellarg($dcm).' 2>/dev/null');
        if ($out && preg_match('/\[([A-Za-z]{2,4})\]/', $out, $m)) {
            return strtoupper($m[1]);
        }

        return null;
    }

    private function dcmToPng(string $dcm, string $png): bool
    {
        @shell_exec('dcm2pnm +on +Wm '.escapeshellarg($dcm).' '.escapeshellarg($png).' 2>/dev/null');

        return is_file($png) && filesize($png) > 0;
    }

    private function rrmdir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getRealPath()) : @unlink($f->getRealPath());
        }
        @rmdir($dir);
    }
}
