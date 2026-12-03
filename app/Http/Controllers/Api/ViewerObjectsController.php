<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Clinical\Services\LocalDicomService;
use App\Domain\Pacs\Viewer\FilmPrinter;
use App\Domain\Pacs\Viewer\KeyObjectWriter;
use App\Domain\Pacs\Viewer\PacsObjectStore;
use App\Domain\Pacs\Viewer\PresentationStateWriter;
use App\Domain\Pacs\Viewer\SecondaryCaptureWriter;
use App\Domain\Pacs\Viewer\DicomUid;
use App\Domain\Pacs\Viewer\ViewerObjectException;
use App\Domain\Pacs\Viewer\ViewerObjectReader;
use App\Domain\Pacs\Viewer\ViewerQuota;
use App\Domain\Pacs\Viewer\ViewerStudy;
use App\Enums\StudyStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Interpretation;
use App\Models\PacsStudy;
use App\Models\Study;
use App\Models\StudyImage;
use App\Support\ImagingScope;
use App\Support\UsageLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Lo que la extensión del visor (public/ohif/exclie/visor-exclie.js) pide al servidor:
 *  - GSPS y KO (IHE CPI y KIN): listar y leer los del estudio, y crear nuevos validados con DCMTK y guardados en el
 *    PACS (Orthanc, con su usuario de escritura) o junto al ZIP del estudio;
 *  - estudios previos del paciente, el informe del estudio, el archivo original de una imagen y la película.
 * Solo personal con `ver-imagenes` y dentro de su sede (ImagingScope), igual que el proxy DICOMweb. Crear GSPS y
 * KO pide además `escribir-interpretacion`; leer el informe, `consultar-interpretaciones`; imprimir película,
 * `apoyo-radiologia`. Lo que escribe en el estudio (GSPS, KO, capturas) pide la sede sin el acceso temporal, que
 * solo deja ver (ViewerStudy::allowsWrite). Todo lo que escribe o descarga queda en `audit_log`.
 */
class ViewerObjectsController extends Controller
{
    private const UID = 'regex:/^[0-9]+(\.[0-9]+){1,40}$/';

    public function __construct(
        private readonly PacsObjectStore $store,
        private readonly ViewerObjectReader $reader,
    ) {}

    /** GET /api/viewer/objects?study=: estados de presentación e imágenes clave del estudio, ya leídos. */
    public function index(Request $request): JsonResponse
    {
        $study = $this->study($request, (string) $request->query('study'));
        $tmp = $this->tmpDir();
        try {
            $objects = [];
            foreach ($this->store->objectFiles($study, $tmp) as $file) {
                try {
                    $obj = $this->reader->read($file);
                } catch (ViewerObjectException) {
                    $obj = null;
                }
                if ($obj !== null && ($obj['study'] ?? null) === $study->uid) {
                    $objects[] = $obj;
                }
            }
            usort($objects, fn ($a, $b) => strcmp(($b['date'] ?? '').($b['time'] ?? ''), ($a['date'] ?? '').($a['time'] ?? '')));

            return response()->json(['objects' => $objects, 'can_write' => $this->store->canWrite($study)], 200, ['Cache-Control' => 'no-store']);
        } finally {
            File::deleteDirectory($tmp);
        }
    }

    /** POST /api/viewer/presentation-states: crea el GSPS con las anotaciones y lo guarda en el PACS. */
    public function storePresentationState(Request $request): JsonResponse
    {
        abort_unless(Gate::allows('escribir-interpretacion'), 403, 'Tu puesto no guarda anotaciones en el PACS.');
        $data = $request->validate([
            'study_uid' => ['required', 'string', 'max:64', self::UID],
            'label' => ['nullable', 'string', 'max:64'],
            'images' => ['required', 'array', 'min:1', 'max:3000'],
            'images.*.series' => ['required', 'string', 'max:64', self::UID],
            'images.*.sop' => ['required', 'string', 'max:64', self::UID],
            'images.*.sopClass' => ['required', 'string', 'max:64', self::UID],
            'images.*.rows' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'images.*.columns' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'images.*.pixel_spacing' => ['nullable', 'array', 'size:2'],
            'images.*.pixel_spacing.*' => ['numeric', 'gt:0'],
            'annotations' => ['present', 'array', 'max:500'],
            'annotations.*.tool' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9]+$/'],
            'annotations.*.sop' => ['required', 'string', 'max:64', self::UID],
            'annotations.*.frame' => ['nullable', 'integer', 'min:1'],
            'annotations.*.points' => ['present', 'array', 'max:20'],
            'annotations.*.polyline' => ['nullable', 'array', 'max:2000'],
            'annotations.*.text' => ['nullable', 'string', 'max:1024'],
            'annotations.*.style' => ['nullable', 'array'],
            'voi' => ['nullable', 'array'],
            'voi.window' => ['nullable', 'numeric'],
            'voi.center' => ['nullable', 'numeric'],
            'modality_lut' => ['nullable', 'array'],
            'modality_lut.slope' => ['required_with:modality_lut', 'numeric'],
            'modality_lut.intercept' => ['required_with:modality_lut', 'numeric'],
            'modality_lut.type' => ['nullable', 'string', 'in:HU,US'],
        ]);
        $study = $this->studyToWrite($request, $data['study_uid']);
        $this->assertImagesOfStudy($study, $data['images']);

        return $this->create($request, $study, 'PACS_PR_STORED', 'Estado de presentación guardado desde el visor', function (array $header, string $dir) use ($request, $data) {
            return app(PresentationStateWriter::class)->write($header, [
                'label' => $data['label'] ?? 'ANOTACIONES',
                'description' => $data['label'] ?? null,
                'creator' => $request->user()->name,
                'images' => $data['images'],
                'annotations' => $data['annotations'],
                'voi' => $data['voi'] ?? null,
                'modality_lut' => $data['modality_lut'] ?? null,
            ], $dir);
        }, ['annotations' => count($data['annotations']), 'images' => count($data['images'])]);
    }

    /** POST /api/viewer/key-objects: crea la selección de imágenes clave (KO) y la guarda en el PACS. */
    public function storeKeyObject(Request $request): JsonResponse
    {
        abort_unless(Gate::allows('escribir-interpretacion'), 403, 'Tu puesto no guarda imágenes clave en el PACS.');
        $data = $request->validate([
            'study_uid' => ['required', 'string', 'max:64', self::UID],
            'title_code' => ['nullable', 'string', 'in:'.implode(',', array_keys(KeyObjectWriter::TITLES))],
            'description' => ['nullable', 'string', 'max:1024'],
            'images' => ['required', 'array', 'min:1', 'max:500'],
            'images.*.series' => ['required', 'string', 'max:64', self::UID],
            'images.*.sop' => ['required', 'string', 'max:64', self::UID],
            'images.*.sopClass' => ['required', 'string', 'max:64', self::UID],
            'images.*.frame' => ['nullable', 'integer', 'min:1'],
        ]);
        $study = $this->studyToWrite($request, $data['study_uid']);
        $this->assertImagesOfStudy($study, $data['images']);

        return $this->create($request, $study, 'PACS_KO_STORED', 'Imágenes clave guardadas desde el visor', function (array $header, string $dir) use ($request, $data) {
            return app(KeyObjectWriter::class)->write($header, [
                'title_code' => $data['title_code'] ?? '113000',
                'description' => $data['description'] ?? '',
                'creator' => $request->user()->name,
                'images' => $data['images'],
            ], $dir);
        }, ['images' => count($data['images'])]);
    }

    /** GET /api/viewer/original/{study}/{series}/{instance}: el archivo DICOM tal cual, con bitácora. */
    public function original(Request $request, string $studyUid, string $series, string $instance): StreamedResponse
    {
        abort_unless(ViewerStudy::valid($series) && ViewerStudy::valid($instance), 404);
        $study = $this->study($request, $studyUid);
        $tmp = $this->tmpDir();
        $path = $this->store->originalFile($study, $series, $instance, $tmp);
        if ($path === null || ! is_file($path)) {
            File::deleteDirectory($tmp);
            abort(404, 'No se encontró la imagen en el PACS.');
        }
        $this->audit($request, 'PACS_ORIGINAL_DOWNLOAD', 'Descarga del DICOM original desde el visor', $study, ['sop' => $instance]);

        // Se transmite y luego se borra la copia temporal (las de Orthanc); los del ZIP no se tocan.
        return response()->streamDownload(function () use ($path, $tmp) {
            readfile($path);
            File::deleteDirectory($tmp);
        }, $instance.'.dcm', ['Content-Type' => 'application/dicom', 'Cache-Control' => 'no-store, private']);
    }

    /**
     * GET /api/viewer/priors?study=&same_modality=1&max=1: estudios anteriores del mismo paciente con imágenes, de
     * los que el usuario puede ver, del más reciente al más viejo.
     */
    public function priors(Request $request): JsonResponse
    {
        $study = $this->study($request, (string) $request->query('study'));
        $same = filter_var($request->query('same_modality', true), FILTER_VALIDATE_BOOL);
        $max = max(1, min((int) config('viewer.max_priors', 3), (int) $request->query('max', 1)));
        $app = $study->firstStudy();
        if ($app === null || ! $app->patient_id) {
            return response()->json(['priors' => [], 'same_modality_ct' => false]);
        }
        $user = $request->user();
        [$currentDate, $currentModalities] = $this->dateAndModalities($study);

        $candidates = [];
        $pacs = PacsStudy::query()->whereIn('study_instance_uid', PacsStudy::uidsForPatient($app->patient_id))->get();
        foreach ($pacs as $p) {
            if ($p->study_instance_uid === $study->uid || ! ImagingScope::allowsUid($user, $p->study_instance_uid)) {
                continue;
            }
            $candidates[] = ['study_uid' => $p->study_instance_uid, 'date' => optional($p->study_date)->format('Y-m-d') ?? (string) $p->study_date, 'modalities' => $p->modalityList(), 'description' => $p->description];
        }
        // Estudios cargados como ZIP a la app: se abren igual que «Ver imágenes» (launch) para que el visor los conozca.
        $images = StudyImage::query()->whereHas('study', fn ($q) => $q->where('patient_id', $app->patient_id))->whereNotNull('zip_path')->get();
        foreach ($images as $img) {
            if ($img->study && ! ImagingScope::allowsStudy($user, $img->study)) {
                continue;
            }
            $local = $this->launchLocal($img);
            if ($local !== null && $local['study_uid'] !== $study->uid) {
                $candidates[] = $local;
            }
        }

        $priors = collect($candidates)
            ->unique('study_uid')
            ->filter(fn ($c) => $currentDate === null || ($c['date'] ?? '') < $currentDate)
            ->filter(fn ($c) => ! $same || array_intersect($c['modalities'], $currentModalities) !== [])
            ->sortByDesc('date')->take($max)->values()
            ->map(fn ($c) => $c + ['modality' => implode('/', $c['modalities'])]);

        return response()->json([
            'priors' => $priors,
            'current' => ['date' => $currentDate, 'modalities' => $currentModalities],
            'same_modality_ct' => $priors->isNotEmpty() && in_array('CT', $currentModalities, true) && $priors->every(fn ($p) => in_array('CT', $p['modalities'], true)),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /** GET /api/viewer/report?study=: el informe vigente de cada tipo de estudio, como texto. */
    public function report(Request $request): JsonResponse
    {
        abort_unless(Gate::allows('consultar-interpretaciones'), 403, 'Tu puesto no consulta informes.');
        $study = $this->study($request, (string) $request->query('study'));
        $seesDrafts = Gate::allows('ver-interpretaciones');
        $reports = [];
        foreach ($study->studies as $app) {
            $current = Interpretation::query()->where('study_id', $app->id)->where('is_current', true)
                ->with(['studyType:id,name', 'user:id,name', 'approver:id,name'])->get();
            foreach ($current as $i) {
                $approved = (int) $i->status === StudyStatus::APROBADO->value || $i->approved_at !== null;
                if (! $approved && ! $seesDrafts) {
                    continue;
                }
                $reports[] = [
                    'study_type' => $i->studyType?->name,
                    'status_label' => $approved ? 'Firmado' : 'Borrador sin firma',
                    'approved' => $approved,
                    'approved_at' => $i->approved_at?->format('Y-m-d H:i'),
                    'author' => ($i->approver ?? $i->user)?->name,
                    'tecnica' => self::plain($i->tecnica),
                    'text' => self::plain($i->text),
                    'impresion' => self::plain($i->impresion),
                ];
            }
        }
        $this->audit($request, 'PACS_REPORT_VIEW', 'Consulta del informe desde el visor', $study, ['reports' => count($reports)]);

        return response()->json(['reports' => $reports], 200, ['Cache-Control' => 'no-store']);
    }

    /** POST /api/viewer/film: imprime en la impresora DICOM las imágenes elegidas, en el formato pedido. */
    public function film(Request $request): JsonResponse
    {
        abort_unless(Gate::allows('apoyo-radiologia'), 403, 'Tu puesto no imprime películas.');
        $data = $request->validate([
            'study_uid' => ['required', 'string', 'max:64', self::UID],
            'images' => ['required', 'array', 'min:1', 'max:20'],
            'images.*' => ['required', 'string', 'max:12000000', 'regex:/^data:image\/(jpeg|png);base64,/'],
            'rows' => ['required', 'integer', 'min:1', 'max:5'],
            'columns' => ['required', 'integer', 'min:1', 'max:5'],
            'film_size' => ['required', 'string', 'in:'.implode(',', (array) config('viewer.print.film_sizes'))],
            'copies' => ['nullable', 'integer', 'min:1', 'max:5'],
        ]);
        abort_if(count($data['images']) > $data['rows'] * $data['columns'], 422, 'Hay más imágenes que cuadros en la película.');
        $study = $this->study($request, $data['study_uid']);
        $jpegs = array_map(fn ($u) => (string) base64_decode(substr($u, strpos($u, ',') + 1), true), $data['images']);

        $dir = $this->tmpDir();
        try {
            $result = app(FilmPrinter::class)->print($study->header($this->store), $jpegs, $data['rows'], $data['columns'], $data['film_size'], (int) ($data['copies'] ?? 1), $dir);
        } catch (ViewerObjectException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 422);
        } finally {
            File::deleteDirectory($dir);
        }
        $this->audit($request, 'PACS_FILM_PRINT', 'Película enviada a la impresora DICOM', $study, $result);

        return response()->json($result + ['message' => 'Película enviada a '.$result['printer'].' ('.$result['images'].' imágenes, '.$result['layout'].').']);
    }

    /**
     * POST /api/viewer/secondary-captures: una serie de capturas secundarias en el estudio. `reformat`: cortes de un
     * plano elegido en el MPR (número y separación los fija el visor); `digitized`: una imagen sin DICOM (placa
     * escaneada, foto) que luego se calibra con la línea de calibración.
     */
    public function storeSecondaryCaptures(Request $request): JsonResponse
    {
        abort_unless(Gate::allows('apoyo-radiologia'), 403, 'Tu puesto no agrega imágenes al estudio.');
        $data = $request->validate([
            'study_uid' => ['required', 'string', 'max:64', self::UID],
            'kind' => ['required', 'string', 'in:reformat,digitized'],
            'description' => ['nullable', 'string', 'max:64'],
            'images' => ['required', 'array', 'min:1', 'max:200'],
            'images.*' => ['required', 'string', 'max:12000000', 'regex:/^data:image\/(jpeg|png);base64,/'],
        ]);
        $study = $this->studyToWrite($request, $data['study_uid']);
        if (! $this->store->canWrite($study)) {
            return response()->json(['message' => 'El PACS no tiene configurada la escritura del visor (PACS_ORTHANC_WRITE_USER y PACS_ORTHANC_WRITE_PASSWORD).'], 503);
        }
        // Lo más pesado del visor: en el demo público se puede apagar (DEMO_PUBLICO_CAPTURAS) y, encendido, lleva un
        // tope de imágenes por serie además de la cuota diaria en bytes (B2, UsageLimits y ViewerQuota).
        $limits = UsageLimits::for($request->user());
        if (! $limits->viewerCaptures) {
            return response()->json(['message' => 'Las capturas del visor no se guardan en este demo.'], 403);
        }
        if (count($data['images']) > $limits->viewerCaptureImages) {
            return response()->json(['message' => 'En este demo una serie guarda hasta '.$limits->viewerCaptureImages.' imágenes.'], 422);
        }
        $reformat = $data['kind'] === 'reformat';
        $description = $data['description'] ?? ($reformat ? 'REFORMATEO' : 'IMAGEN DIGITALIZADA');
        $dir = $this->tmpDir();
        $series = DicomUid::make();
        $stored = [];
        try {
            $header = $study->header($this->store);
            foreach (array_values($data['images']) as $i => $url) {
                $bytes = (string) base64_decode(substr($url, strpos($url, ',') + 1), true);
                $file = app(SecondaryCaptureWriter::class)->write($header, $bytes, $series, $i + 1, $dir, $description, $reformat ? 9004 : 9005);
                // Cuota diaria en bytes del objeto que de verdad se guarda (revisión de seguridad 2.0, B2), reservada
                // antes de guardar y devuelta si el guardado falla.
                $size = (int) filesize($file);
                $keys = ViewerQuota::consume($request->user(), $size, $this->localStoreDir($study));
                try {
                    $stored[] = $this->store->store($study, $file);
                } catch (\Throwable $e) {
                    ViewerQuota::release($keys, $size);
                    throw $e;
                }
            }
        } catch (ViewerObjectException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 422);
        } finally {
            File::deleteDirectory($dir);
        }
        $this->audit($request, 'PACS_SC_STORED', $reformat ? 'Serie reformateada guardada desde el visor' : 'Imagen digitalizada agregada desde el visor', $study, ['kind' => $data['kind'], 'images' => count($stored), 'series' => $series]);

        return response()->json(['series' => $series, 'images' => count($stored), 'stored_in' => $stored[0]['stored_in'] ?? null], 201);
    }

    // ── Apoyo ─────────────────────────────────────────────────────────────────────────────────────────

    /** Carpeta local donde se guardan los objetos de un estudio cargado como ZIP (null si van al PACS). */
    private function localStoreDir(ViewerStudy $study): ?string
    {
        return $study->source === 'local' ? (string) config('viewer.local_objects_path') : null;
    }

    private function study(Request $request, string $uid): ViewerStudy
    {
        $study = ViewerStudy::resolve($uid);
        abort_if($study === null, 404, 'Estudio no válido.');
        abort_unless($study->allows($request->user()), 403, 'No autorizado para este estudio.');

        return $study;
    }

    /**
     * Como study(), para lo que escribe en el estudio (GSPS, KO, capturas): el acceso temporal solo deja ver
     * (matriz 2, renglón 15). Lo único que separa allows() de allowsWrite() es ese acceso, de ahí el mensaje.
     */
    private function studyToWrite(Request $request, string $uid): ViewerStudy
    {
        $study = $this->study($request, $uid);
        abort_unless($study->allowsWrite($request->user()), 403, 'Con un acceso temporal solo puedes ver este estudio.');

        return $study;
    }

    /**
     * Crea el objeto con DCMTK en una carpeta temporal, lo guarda y deja bitácora.
     *
     * @param  callable(array, string): array{path: string, sop: string, series: string, validation: string}  $build
     */
    private function create(Request $request, ViewerStudy $study, string $action, string $description, callable $build, array $extra): JsonResponse
    {
        if (! $this->store->canWrite($study)) {
            return response()->json(['message' => 'El PACS no tiene configurada la escritura del visor (PACS_ORTHANC_WRITE_USER y PACS_ORTHANC_WRITE_PASSWORD).'], 503);
        }
        $dir = $this->tmpDir();
        try {
            $made = $build($study->header($this->store), $dir);
            $size = (int) filesize($made['path']);
            $keys = ViewerQuota::consume($request->user(), $size, $this->localStoreDir($study));
            try {
                $stored = $this->store->store($study, $made['path']);
            } catch (\Throwable $e) {
                ViewerQuota::release($keys, $size);
                throw $e;
            }
        } catch (ViewerObjectException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 422);
        } finally {
            File::deleteDirectory($dir);
        }
        $this->audit($request, $action, $description, $study, $extra + ['sop' => $made['sop'], 'stored_in' => $stored['stored_in']]);

        return response()->json(['sop' => $made['sop'], 'series' => $made['series'], 'stored_in' => $stored['stored_in'], 'validation' => $made['validation']], 201);
    }

    /** En estudios cargados como ZIP se comprueba que cada imagen referenciada sea del estudio. */
    private function assertImagesOfStudy(ViewerStudy $study, array $images): void
    {
        if ($study->source !== 'local') {
            return;
        }
        $index = app(LocalDicomService::class)->resolveStudy((string) $study->localUid)['index'];
        $series = $index['studies'][$study->uid]['series'] ?? [];
        foreach ($images as $img) {
            abort_unless(isset($series[$img['series']]['instances'][$img['sop']]), 422, 'Una imagen no pertenece al estudio.');
        }
    }

    /** @return array{0: ?string, 1: list<string>} fecha (Y-m-d) y modalidades del estudio abierto */
    private function dateAndModalities(ViewerStudy $study): array
    {
        if ($study->source === 'local') {
            $index = app(LocalDicomService::class)->resolveStudy((string) $study->localUid)['index'];
            $s = $index['studies'][$study->uid] ?? [];
            $mods = array_values(array_unique(array_map(fn ($x) => (string) ($x['modality'] ?? ''), $s['series'] ?? [])));

            return [self::isoDate($s['study_date'] ?? null), array_values(array_filter($mods))];
        }
        $p = PacsStudy::query()->where('study_instance_uid', $study->uid)->first();

        return [$p?->study_date ? (is_string($p->study_date) ? $p->study_date : $p->study_date->format('Y-m-d')) : null, $p?->modalityList() ?? []];
    }

    /** @return array{study_uid: string, date: ?string, modalities: list<string>, description: ?string}|null */
    private function launchLocal(StudyImage $img): ?array
    {
        $local = "LOCAL-{$img->id}";
        try {
            $index = app(LocalDicomService::class)->resolveStudy($local)['index'];
        } catch (Throwable) {
            return null;
        }
        $uid = array_key_first($index['studies'] ?? []);
        if (! $uid) {
            return null;
        }
        // Un ZIP con el UID de un estudio del PACS o de otro ZIP no se lista como previo local (I9).
        if (! \App\Domain\Pacs\Viewer\LocalUidMap::claim((string) $uid, $local)) {
            return null;
        }
        $s = $index['studies'][$uid];
        $mods = array_values(array_filter(array_unique(array_map(fn ($x) => (string) ($x['modality'] ?? ''), $s['series'] ?? []))));

        return ['study_uid' => (string) $uid, 'date' => self::isoDate($s['study_date'] ?? null), 'modalities' => $mods, 'description' => $s['description'] ?? null];
    }

    private static function isoDate(?string $d): ?string
    {
        return $d && preg_match('/^(\d{4})(\d{2})(\d{2})$/', $d, $m) ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
    }

    /** HTML del editor de informes a texto plano con saltos de línea. */
    private static function plain(?string $html): ?string
    {
        if ($html === null || trim($html) === '') {
            return null;
        }
        $text = preg_replace('#<(br|/p|/div|/li|/h[1-6])\s*/?>#i', "\n", $html);
        $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }

    private function tmpDir(): string
    {
        $dir = storage_path('app/private/viewer-tmp/'.Str::uuid());
        File::ensureDirectoryExists($dir, 0750);

        return $dir;
    }

    private function audit(Request $request, string $action, string $description, ViewerStudy $study, array $extra): void
    {
        $app = $study->firstStudy();
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'description' => $description,
            'patient_id' => $app?->patient_id,
            'study_id' => $app?->id,
            'new_values' => ['study_uid' => $study->uid, 'source' => $study->source] + $extra,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
