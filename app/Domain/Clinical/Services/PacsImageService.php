<?php

declare(strict_types=1);

namespace App\Domain\Clinical\Services;

use App\Models\Study;
use App\Models\StudyImage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Materializa PNGs de un estudio del PACS externo (ExcliePACS / Orthanc del iMac) para que el
 * Apoyo IA (MedGemma) y las miniaturas del módulo de interpretaciones puedan usarlos — sin
 * subir un ZIP local. Renderiza server-side vía la REST de Orthanc (inyecta la basic-auth) y
 * crea/actualiza un StudyImage con `png_paths`, reutilizando todo el pipeline de IA ya existente.
 */
class PacsImageService
{
    /** Máximo de cortes representativos a materializar (MedGemma analiza pocas imágenes). */
    private const MAX_PNGS = 8;

    public function configured(): bool
    {
        return \App\Domain\Pacs\PacsEndpoint::configured(); // credenciales + solo loopback o TLS
    }

    /**
     * Descarga cortes representativos del estudio del PACS y los guarda como PNG.
     * Devuelve el StudyImage listo (status 'ready') o null si no hay imágenes servibles.
     */
    public function prepareForStudy(Study $study): ?StudyImage
    {
        $uid = $study->pacs_study_uid;
        if (! $uid || ! $this->configured()) {
            return null;
        }

        $cfg = config('services.pacs');
        $base = rtrim($cfg['base_url'], '/');
        $client = fn () => Http::withBasicAuth($cfg['user'], $cfg['password'])->timeout(30);

        try {
            // 1) StudyInstanceUID → id interno de Orthanc
            $found = $client()->post($base.'/tools/find', [
                'Level' => 'Study',
                'Query' => ['StudyInstanceUID' => $uid],
            ])->json();
            if (empty($found) || ! is_array($found)) {
                return null;
            }
            $orthancStudyId = $found[0];

            // 2) series del estudio
            $studyInfo = $client()->get($base.'/studies/'.$orthancStudyId)->json();
            $seriesIds = $studyInfo['Series'] ?? [];
            if (empty($seriesIds)) {
                return null;
            }

            // 3) muestrear instancias: el corte medio de cada serie; si hay pocas series, más de la mayor
            $modality = null;
            $picks = [];        // ids de instancia
            $biggest = ['count' => 0, 'insts' => []];
            foreach ($seriesIds as $sid) {
                $ser = $client()->get($base.'/series/'.$sid)->json();
                $modality = $modality ?: ($ser['MainDicomTags']['Modality'] ?? null);
                $insts = $ser['Instances'] ?? [];
                if (empty($insts)) {
                    continue;
                }
                $picks[] = $insts[intdiv(count($insts), 2)];
                if (count($insts) > $biggest['count']) {
                    $biggest = ['count' => count($insts), 'insts' => $insts];
                }
                if (count($picks) >= self::MAX_PNGS) {
                    break;
                }
            }
            // Estudios de 1-2 series con muchos cortes (CT/MR): añadir cortes espaciados de la serie mayor.
            if (count($picks) < self::MAX_PNGS && $biggest['count'] > 3) {
                $n = self::MAX_PNGS - count($picks);
                $insts = $biggest['insts'];
                $step = max(1, intdiv(count($insts), $n + 1));
                for ($k = 1; $k <= $n; $k++) {
                    $idx = $k * $step;
                    if (isset($insts[$idx]) && ! in_array($insts[$idx], $picks, true)) {
                        $picks[] = $insts[$idx];
                    }
                }
            }

            // 4) render PNG de cada instancia (preview → rendered → skip)
            $disk = (string) config('filesystems.uploads_disk', 'local');
            $dir = "studies/{$study->id}/pacs/".Str::random(8);
            $pngPaths = [];
            foreach (array_slice($picks, 0, self::MAX_PNGS) as $i => $iid) {
                $png = $this->renderInstance($client, $base, $iid);
                if ($png !== null) {
                    $path = $dir."/corte-{$i}.png";
                    Storage::disk($disk)->put($path, $png);
                    $pngPaths[] = $path;
                }
            }
            if (empty($pngPaths)) {
                Log::warning('PacsImageService: sin PNGs servibles', ['study' => $study->id, 'uid' => $uid]);

                return null;
            }

            // 5) StudyImage (reemplaza el previo materializado del PACS para este estudio)
            StudyImage::where('study_id', $study->id)
                ->where('original_name', 'PACS del sitio')
                ->get()->each(function (StudyImage $old) {
                    \App\Models\StudyAiAnalysis::where('study_image_id', $old->id)->delete();
                    $old->delete();
                });

            // Sin pacs_url: así el módulo lo trata como estudio con imágenes (miniaturas + Apoyo IA
            // MedGemma), no como enlace externo. El visor OHIF ya está en el bloque "Visor Exclie".
            return StudyImage::create([
                'study_id' => $study->id,
                'status' => 'ready',
                'disk' => $disk,
                'modality' => $modality ?: 'PACS',
                'png_paths' => $pngPaths,
                'image_count' => count($pngPaths),
                'original_name' => 'PACS del sitio',
            ]);
        } catch (\Throwable $e) {
            Log::error('PacsImageService: error preparando imágenes del PACS', [
                'study' => $study->id, 'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /** Render de una instancia a PNG (8-bit) vía Orthanc; intenta /preview y cae a /rendered. */
    private function renderInstance(callable $client, string $base, string $instanceId): ?string
    {
        foreach (['preview', 'rendered'] as $endpoint) {
            try {
                $resp = $client()->withHeaders(['Accept' => 'image/png'])
                    ->get($base.'/instances/'.$instanceId.'/'.$endpoint);
                if ($resp->ok() && strlen($resp->body()) > 0) {
                    return $resp->body();
                }
            } catch (\Throwable $e) {
                // siguiente endpoint
            }
        }

        return null;
    }
}
