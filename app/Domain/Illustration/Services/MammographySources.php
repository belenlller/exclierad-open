<?php

namespace App\Domain\Illustration\Services;

use App\Domain\Illustration\Exceptions\IllustrationException;
use App\Domain\Pacs\PacsEndpoint;
use App\Models\Study;
use App\Models\StudyImage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Vistas del estudio sobre las que se puede ilustrar, y su imagen renderizada. SOLO LECTURA.
 *
 * Dos orígenes, los mismos de los que hoy come la pestaña «Imágenes»:
 *  - PACS (Orthanc): todos los StudyInstanceUID del estudio (`Study::pacsUids()`: el principal y los
 *    que ligó `rad:pacs-ligar`). Se consulta por DICOMweb, el mismo plugin y la misma regla de
 *    transporte que el visor (`App\Domain\Pacs\DicomWebProxy`, `PacsEndpoint`: solo loopback o TLS), y
 *    todo con GET (QIDO para listar, WADO-RS `/rendered` para pedir la instancia como JPEG). No hay POST,
 *    PUT ni DELETE: la ilustración nunca escribe en el PACS, ni crea filas en las tablas de imágenes.
 *  - PNG ya cargados del estudio (`study_images.png_paths`: ZIP subido o «Preparar para Apoyo IA»).
 *    Se leen del disco; no se crea ni modifica nada.
 *
 * Una vista se identifica con una clave opaca (`pacs:<estudio>:<serie>:<instancia>` o
 * `local:<id>:<índice>`).
 * La clave que manda el navegador solo se acepta si está en la lista calculada AQUÍ para ESE
 * estudio: así nadie pide una instancia de otro estudio cambiando un UID (IDOR).
 */
class MammographySources
{
    /** Tope de vistas listadas (una mastografía de cuatro vistas, más repeticiones o magnificaciones). */
    private const MAX_VIEWS = 12;

    /** Tope del binario renderizado que se acepta del PACS. */
    private const MAX_BYTES = 40 * 1024 * 1024;

    /**
     * Proyección por código de ViewCodeSequence (0054,0220), DICOM CID 4014 «View for Mammography»:
     * SNOMED CT y su equivalente SRT antiguo. Solo los que se comprobaron; el resto sale por el texto
     * de CodeMeaning (VIEW_MEANINGS). La mastografía del demo (CMMD) trae 399162004 y 399368009 y no
     * trae ViewPosition (0018,5101): comprobado con dcmdump en sus cuatro instancias.
     */
    private const VIEW_CODES = [
        '399162004' => 'CC', 'R-10242' => 'CC',
        '399368009' => 'MLO', 'R-10226' => 'MLO',
    ];

    /** CodeMeaning normalizado (solo letras) → abreviatura. Los más específicos primero. */
    private const VIEW_MEANINGS = [
        'craniocaudalexaggeratedlaterally' => 'XCCL',
        'craniocaudalexaggeratedmedially' => 'XCCM',
        'caudocranial' => 'FB',
        'mediolateraloblique' => 'MLO',
        'lateromedialoblique' => 'LMO',
        'superolateraltoinferomedialoblique' => 'SIO',
        'craniocaudal' => 'CC',
        'mediolateral' => 'ML',
        'lateromedial' => 'LM',
        'cleavage' => 'CV',
    ];

    /** Credenciales y regla de transporte del PACS (la misma del visor y del ligado). */
    public function pacsConfigured(): bool
    {
        return PacsEndpoint::configured();
    }

    /**
     * @return array{views: list<array{key: string, type: string, label: string}>, pacs_error: ?string}
     */
    public function list(Study $study): array
    {
        $views = [];
        $pacsError = null;

        if ($study->pacsUids() !== [] && $this->pacsConfigured()) {
            try {
                $views = $this->pacsViews($study);
            } catch (\Throwable $e) {
                Log::warning('Ilustración: no se pudo listar el PACS', ['study' => $study->id, 'error' => $e->getMessage()]);
                $pacsError = 'No se pudo consultar el PACS en este momento.';
            }
        }

        foreach ($this->localViews($study) as $v) {
            $views[] = $v;
        }

        return ['views' => self::numberRepeated(array_slice($views, 0, self::MAX_VIEWS)), 'pacs_error' => $pacsError];
    }

    /**
     * Ningún rótulo se repite en el selector: si dos vistas quedan con el mismo («Vista izquierda» ×2,
     * o dos «CC derecha» por una repetición), se numeran en su orden («Vista izquierda 1», «… 2»).
     */
    public static function numberRepeated(array $views): array
    {
        $counts = array_count_values(array_column($views, 'label'));
        $seen = [];
        foreach ($views as &$v) {
            if (($counts[$v['label']] ?? 0) > 1) {
                $seen[$v['label']] = ($seen[$v['label']] ?? 0) + 1;
                $v['label'] .= ' '.$seen[$v['label']];
            }
        }
        unset($v);

        return $views;
    }

    /** La vista que corresponde a la clave, si pertenece a este estudio. */
    public function find(Study $study, string $key): ?array
    {
        foreach ($this->list($study)['views'] as $v) {
            if (hash_equals($v['key'], $key)) {
                return $v;
            }
        }

        return null;
    }

    /** Binario de la vista (JPEG o PNG). Lanza si no se puede obtener. */
    public function fetch(Study $study, array $view): string
    {
        $binary = $view['type'] === 'pacs'
            ? $this->renderFromPacs((string) $view['study_uid'], $view['series_uid'], $view['instance_uid'])
            : $this->readLocal($study, (int) $view['study_image_id'], (int) $view['idx']);

        if ($binary === null || $binary === '' || @getimagesizefromstring($binary) === false) {
            throw new IllustrationException('No se pudo obtener la imagen de esa vista.');
        }

        return $binary;
    }

    // ── PACS (DICOMweb, solo GET) ─────────────────────────────────────────────

    private function pacsViews(Study $study): array
    {
        $uids = array_values(array_filter($study->pacsUids(), fn ($u) => preg_match('/^[0-9.]{1,128}$/', (string) $u) === 1));
        if ($uids === []) {
            return [];
        }

        // Caché corta: la pantalla pide la lista, luego la vista previa y luego genera. La «v2» separa
        // los rótulos nuevos (proyección por ViewCodeSequence) de los que hubiera en caché.
        return Cache::remember('illustration:pacs-views:v2:'.$study->id.':'.md5(implode('|', $uids)), 300, function () use ($uids) {
            $views = [];
            foreach ($uids as $uid) {
                foreach ($this->seriesViews($uid, count($views)) as $v) {
                    $views[] = $v;
                    if (count($views) >= self::MAX_VIEWS) {
                        return $views;
                    }
                }
            }

            return $views;
        });
    }

    /** Vistas MG de un StudyInstanceUID. */
    private function seriesViews(string $uid, int $already): array
    {
        $series = $this->qido("studies/{$uid}/series");
        $views = [];
        foreach ($series as $s) {
            $seriesUid = $this->tag($s, '0020000E');
            if (! $seriesUid || ! preg_match('/^[0-9.]{1,128}$/', $seriesUid)) {
                continue;
            }
            if (strtoupper((string) $this->tag($s, '00080060')) !== 'MG') {
                continue;
            }
            // ViewPosition y ImageLaterality para rotular la vista (CC/MLO, derecha/izquierda). La consulta
            // QIDO se deja como estaba (probada contra el Orthanc de producción); la proyección que no
            // venga en ViewPosition se busca en ViewCodeSequence de los metadatos de la serie.
            $instances = $this->qido("studies/{$uid}/series/{$seriesUid}/instances", ['includefield' => '00185101,00200062']);
            usort($instances, fn ($a, $b) => (int) $this->tag($a, '00200013') <=> (int) $this->tag($b, '00200013'));

            $meta = null;
            foreach ($instances as $inst) {
                $sop = $this->tag($inst, '00080018');
                if (! $sop || ! preg_match('/^[0-9.]{1,128}$/', $sop)) {
                    continue;
                }
                $projection = $this->projection($inst);
                $laterality = $this->tag($inst, '00200062');
                if ($projection === null || $laterality === null) {
                    $meta ??= $this->seriesMetadata($uid, $seriesUid);
                    $projection ??= isset($meta[$sop]) ? $this->projection($meta[$sop]) : null;
                    $laterality ??= isset($meta[$sop]) ? $this->tag($meta[$sop], '00200062') : null;
                }
                $views[] = [
                    'key' => "pacs:{$uid}:{$seriesUid}:{$sop}",
                    'type' => 'pacs',
                    'study_uid' => $uid,
                    'series_uid' => $seriesUid,
                    'instance_uid' => $sop,
                    'label' => $this->viewLabel($laterality, $projection, $already + count($views) + 1),
                ];
            }
        }

        return $views;
    }

    /**
     * Metadatos DICOM de la serie (WADO-RS, GET, el mismo que usa el visor) indexados por
     * SOPInstanceUID. Si fallan, no pasa nada: la vista se rotula con lo que haya y se numera.
     *
     * @return array<string, array>
     */
    private function seriesMetadata(string $uid, string $seriesUid): array
    {
        try {
            $out = [];
            foreach ($this->qido("studies/{$uid}/series/{$seriesUid}/metadata") as $item) {
                $sop = is_array($item) ? $this->tag($item, '00080018') : null;
                if ($sop) {
                    $out[$sop] = $item;
                }
            }

            return $out;
        } catch (\Throwable $e) {
            Log::warning('Ilustración: no se pudieron leer los metadatos de la serie', ['error' => $e->getMessage()]);

            return [];
        }
    }

    /** Proyección (CC, MLO…): ViewPosition si viene; si no, ViewCodeSequence (código o texto). */
    private function projection(array $item): ?string
    {
        $pos = strtoupper(trim((string) $this->tag($item, '00185101')));
        if ($pos !== '' && preg_match('/^[A-Z]{1,6}$/', $pos)) {
            return $pos;
        }

        $code = $item['00540220']['Value'][0] ?? null;
        if (! is_array($code)) {
            return null;
        }
        $value = trim((string) $this->tag($code, '00080100'));
        if (isset(self::VIEW_CODES[$value])) {
            return self::VIEW_CODES[$value];
        }

        $meaning = preg_replace('/[^a-z]/', '', strtolower((string) $this->tag($code, '00080104')));
        foreach (self::VIEW_MEANINGS as $text => $abbr) {
            if ($meaning !== '' && str_starts_with($meaning, $text)) {
                return $abbr;
            }
        }

        return null;
    }

    private function qido(string $path, array $query = []): array
    {
        $cfg = config('services.pacs');
        $resp = Http::withBasicAuth((string) $cfg['user'], (string) $cfg['password'])
            ->withHeaders(['Accept' => 'application/dicom+json'])
            ->timeout(20)
            ->get(rtrim((string) $cfg['base_url'], '/').'/dicom-web/'.$path, $query);

        // 404 = el estudio no está en ese PACS: no hay vistas, no es una falla de conexión.
        if ($resp->status() === 404) {
            return [];
        }
        if (! $resp->successful()) {
            throw new IllustrationException("PACS respondió {$resp->status()}.");
        }

        $data = $resp->json();

        return is_array($data) ? $data : [];
    }

    /** WADO-RS rendered: la instancia como JPEG 8 bits con su ventana de presentación. */
    private function renderFromPacs(string $study, string $series, string $instance): ?string
    {
        $cfg = config('services.pacs');
        $base = rtrim((string) $cfg['base_url'], '/')."/dicom-web/studies/{$study}/series/{$series}/instances/{$instance}";

        foreach (['/rendered', '/frames/1/rendered'] as $suffix) {
            try {
                $resp = Http::withBasicAuth((string) $cfg['user'], (string) $cfg['password'])
                    ->withHeaders(['Accept' => 'image/jpeg'])
                    ->timeout(60)
                    ->get($base.$suffix);
                if ($resp->successful() && strlen($resp->body()) > 0 && strlen($resp->body()) <= self::MAX_BYTES) {
                    return $resp->body();
                }
            } catch (\Throwable $e) {
                Log::warning('Ilustración: no se pudo renderizar la vista del PACS', ['error' => $e->getMessage()]);
            }
        }

        return null;
    }

    private function tag(array $item, string $tag): ?string
    {
        $v = $item[$tag]['Value'][0] ?? null;

        return $v === null ? null : (string) (is_array($v) ? ($v['Alphabetic'] ?? '') : $v);
    }

    private function viewLabel(?string $laterality, ?string $position, int $n): string
    {
        $lado = match (strtoupper((string) $laterality)) {
            'L' => 'izquierda',
            'R' => 'derecha',
            default => null,
        };
        $pos = $position ? strtoupper(trim($position)) : null;

        if ($pos && $lado) {
            return "{$pos} {$lado}";
        }

        return $pos ?: ($lado ? "Vista {$lado}" : "Vista {$n}");
    }

    // ── PNG ya cargados del estudio (solo lectura) ────────────────────────────

    private function localViews(Study $study): array
    {
        $views = [];
        $n = 0;
        $images = StudyImage::where('study_id', $study->id)->where('status', 'ready')
            ->whereNull('pacs_url')->orderBy('id')->get();

        foreach ($images as $img) {
            foreach (array_keys($img->png_paths ?? []) as $idx) {
                $n++;
                $views[] = [
                    'key' => "local:{$img->id}:{$idx}",
                    'type' => 'local',
                    'study_image_id' => $img->id,
                    'idx' => (int) $idx,
                    'label' => "Imagen cargada {$n}",
                ];
            }
        }

        return $views;
    }

    private function readLocal(Study $study, int $studyImageId, int $idx): ?string
    {
        $img = StudyImage::where('study_id', $study->id)->find($studyImageId);
        $path = $img?->png_paths[$idx] ?? null;
        if (! $img || ! $path) {
            return null;
        }
        $disk = Storage::disk($img->disk ?: config('filesystems.uploads_disk', 'local'));

        return $disk->exists($path) ? $disk->get($path) : null;
    }
}
