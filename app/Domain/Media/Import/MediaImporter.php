<?php

namespace App\Domain\Media\Import;

use App\Domain\Media\Dcmtk;
use App\Domain\Media\NonDicom\ObjectContext;
use App\Domain\Media\PacsStoreClient;
use App\Domain\Pacs\NameMatcher;
use App\Models\AuditLog;
use App\Models\MediaImport;
use App\Models\Patient;
use App\Support\DiskSpace;
use App\Support\UsageLimits;
use App\Support\Zip\ByteBudget;
use App\Support\Zip\ZipExpander;
use App\Support\Zip\ZipLimitExceeded;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Carga de estudios previos entregados en CD/DVD u otro medio (cédula 6), con el flujo del perfil IHE IRWF
 * (Import Reconciliation Workflow):
 *
 *  1. Subida desde el navegador de la carpeta del disco o de un ZIP, por partes (append-only).
 *  2. Validación con DCMTK: qué archivos son DICOM, si trae DICOMDIR, y un resumen por estudio.
 *  3. Conciliación: el personal elige el expediente de la app. Al enviar, PatientID, nombre, nacimiento y
 *     sexo se reescriben con los de la app (dcmodify sobre una copia) y el ID del disco queda en Other
 *     Patient IDs Sequence (0010,1002) con su emisor.
 *  4. Envío al PACS por C-STORE (dcmsend). rad:pacs-ligar los liga como cualquier estudio.
 *
 * Al terminar se borran los archivos subidos; queda solo el resumen sin píxeles.
 */
class MediaImporter
{
    private const MEDIA_DIRECTORY_SOP = '1.2.840.10008.1.3.10';

    private const TAGS = [
        '0002,0002', '0002,0010', '0008,0020', '0008,0050', '0008,0060', '0008,1030', '0010,0010', '0010,0020',
        '0010,0021', '0010,0030', '0010,0040', '0020,000D', '0020,000E',
    ];

    public function __construct(private readonly Dcmtk $dcmtk, private readonly PacsStoreClient $store) {}

    public function filesDir(MediaImport $import): string
    {
        return Storage::disk('local')->path($import->workDir().'/archivos');
    }

    /**
     * Agrega una parte de un archivo subido. `index` identifica el archivo dentro de la importación;
     * `offset` debe ser el tamaño actual (las partes llegan en orden y no se reescriben).
     */
    public function appendChunk(MediaImport $import, int $index, string $relativePath, int $offset, string $chunkPath): void
    {
        if ($import->status !== MediaImport::UPLOADING) {
            throw new RuntimeException('Esta importación ya no recibe archivos.');
        }
        if ($index < 0 || $index >= (int) config('medios.import.max_files', 20000)) {
            throw new RuntimeException('Demasiados archivos para una sola importación.');
        }
        $dir = $this->filesDir($import);
        File::ensureDirectoryExists($dir);
        $target = $dir.'/f'.$index;
        $current = is_file($target) ? filesize($target) : 0;
        if ($offset !== $current) {
            throw new RuntimeException('Parte fuera de orden.');
        }
        $size = (int) filesize($chunkPath);
        // Topes en bytes reales: por importación, por persona (todas sus importaciones abiertas) y de toda la
        // instalación, más la reserva de disco del servidor (revisión de seguridad 2.0, B2).
        $limits = UsageLimits::forUserId($import->uploaded_by);
        if ($import->bytes + $size > $limits->bytes($limits->importMb)) {
            throw new RuntimeException('La importación rebasa el tamaño permitido.');
        }
        if (MediaImport::openBytes($import->uploaded_by) + $size > $limits->bytes($limits->importUserMb)) {
            throw new RuntimeException('Tus importaciones sin terminar ya ocupan lo permitido: envía o descarta alguna.');
        }
        if (MediaImport::openBytes() + $size > $limits->bytes($limits->importTotalMb)) {
            throw new RuntimeException('El servidor tiene demasiadas importaciones sin terminar; intenta más tarde.');
        }
        DiskSpace::ensure($dir, $size);
        $in = fopen($chunkPath, 'rb');
        $out = fopen($target, 'ab');
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);

        $isNew = $current === 0;
        $import->bytes += $size;
        if ($isNew) {
            $import->files_count++;
            if (strcasecmp(basename(str_replace('\\', '/', $relativePath)), 'DICOMDIR') === 0) {
                $import->has_dicomdir = true;
            }
        }
        $import->save();
    }

    /** Valida y resume. Abre los ZIP subidos (con nombres propios, sin zip-slip). */
    public function analyze(MediaImport $import): MediaImport
    {
        $dir = $this->filesDir($import);
        if (! is_dir($dir)) {
            throw new RuntimeException('No se subió ningún archivo.');
        }
        try {
            $files = $this->expandZips($import, $dir);
        } catch (ZipLimitExceeded $e) {
            // Se descarta todo: lo escrito no se queda en disco ni se puede reintentar sobre los restos.
            Storage::disk('local')->deleteDirectory($import->workDir());
            $import->forceFill(['status' => MediaImport::FAILED, 'error' => $e->getMessage(), 'bytes' => 0])->save();

            throw $e;
        }
        // Desde aquí la importación ocupa lo que de verdad quedó en disco (los ZIP ya abiertos).
        $import->bytes = array_sum(array_map(fn (string $p) => (int) @filesize($p), $files));
        $tags = $this->dcmtk->tags($files, self::TAGS);

        $studies = [];
        $invalid = 0;
        foreach ($files as $f) {
            $t = $tags[$f] ?? [];
            if (($t['0002,0002'] ?? '') === self::MEDIA_DIRECTORY_SOP) {
                $import->has_dicomdir = true;

                continue;
            }
            if (($t['0002,0010'] ?? '') === '' || ($t['0020,000D'] ?? '') === '') {
                $invalid++;

                continue;
            }
            $uid = $t['0020,000D'];
            $studies[$uid] ??= [
                'uid' => $uid,
                'patient_id' => $t['0010,0020'] ?? '',
                'issuer' => $t['0010,0021'] ?? '',
                'patient_name' => str_replace('^', ' ', $t['0010,0010'] ?? ''),
                'birth_date' => self::isoDate($t['0010,0030'] ?? ''),
                'sex' => $t['0010,0040'] ?? '',
                'date' => self::isoDate($t['0008,0020'] ?? ''),
                'description' => $t['0008,1030'] ?? '',
                'accession' => $t['0008,0050'] ?? '',
                'modalities' => [],
                'series' => [],
                'instances' => 0,
            ];
            $studies[$uid]['instances']++;
            $studies[$uid]['series'][$t['0020,000E'] ?? ''] = true;
            if (($m = strtoupper($t['0008,0060'] ?? '')) !== '') {
                $studies[$uid]['modalities'][$m] = true;
            }
        }
        $summary = array_values(array_map(function ($s) {
            $s['modalities'] = array_keys($s['modalities']);
            $s['series'] = count($s['series']);

            return $s;
        }, $studies));
        usort($summary, fn ($a, $b) => strcmp($b['date'] ?? '', $a['date'] ?? ''));

        $import->fill([
            'status' => $summary === [] ? MediaImport::FAILED : MediaImport::ANALYZED,
            'summary' => $summary,
            'invalid_count' => $invalid,
            'error' => $summary === [] ? 'El medio no trae archivos DICOM legibles.' : null,
        ])->save();
        if ($summary === []) {
            // Sin nada que enviar no se guardan los archivos (nadie los usaría).
            Storage::disk('local')->deleteDirectory($import->workDir());
            $import->forceFill(['bytes' => 0])->save();
        }

        return $import;
    }

    /**
     * Expedientes de la app que coinciden con el paciente del disco: nombre (al menos dos palabras) y, si el
     * disco trae fecha de nacimiento, la misma fecha. Solo sugerencias: decide una persona.
     *
     * @return list<array{id: int, full_name: string, birth_date: ?string}>
     */
    public function suggestions(MediaImport $import): array
    {
        $first = ($import->summary ?? [])[0] ?? null;
        if (! $first) {
            return [];
        }
        $tokens = NameMatcher::tokens($first['patient_name'] ?? '');
        $query = Patient::vigentes();
        if (! empty($first['birth_date'])) {
            $query->whereDate('birth_date', $first['birth_date']);
        } elseif (count($tokens) >= 2) {
            $query->where('paternal_last_name', 'like', '%'.mb_substr($tokens[0], 0, 40).'%');
        } else {
            return [];
        }

        return $query->limit(200)->get()
            ->filter(fn (Patient $p) => NameMatcher::agrees($tokens, NameMatcher::patientTokens($p)))
            ->take(5)
            ->map(fn (Patient $p) => ['id' => $p->id, 'full_name' => $p->full_name, 'birth_date' => $p->birth_date?->toDateString()])
            ->values()->all();
    }

    /**
     * Concilia con el expediente y envía al PACS los estudios elegidos.
     *
     * @param  list<string>  $studyUids
     */
    public function send(MediaImport $import, Patient $patient, array $studyUids, ?int $userId): MediaImport
    {
        if ($import->status !== MediaImport::ANALYZED) {
            throw new RuntimeException('La importación no está lista para enviarse.');
        }
        $known = array_column($import->summary ?? [], 'uid');
        $studyUids = array_values(array_intersect($studyUids, $known));
        if ($studyUids === []) {
            throw new RuntimeException('Elige al menos un estudio del medio.');
        }
        $dir = $this->filesDir($import);
        $files = File::files($dir);
        $paths = array_map(fn ($f) => $f->getPathname(), $files);
        $tags = $this->dcmtk->tags($paths, ['0002,0002', '0002,0010', '0010,0020', '0010,0021', '0020,000D']);

        $out = Storage::disk('local')->path($import->workDir().'/envio');
        File::deleteDirectory($out);
        File::ensureDirectoryExists($out);
        $ctx = ObjectContext::forPatient($patient);
        $issuer = 'MEDIO EXTERNO';
        $toSend = [];
        foreach ($paths as $i => $p) {
            $t = $tags[$p] ?? [];
            if (($t['0002,0002'] ?? '') === self::MEDIA_DIRECTORY_SOP || ! in_array($t['0020,000D'] ?? '', $studyUids, true)) {
                continue;
            }
            $copy = $out.'/i'.$i;
            copy($p, $copy);
            $origId = mb_substr((string) ($t['0010,0020'] ?? ''), 0, 64);
            $origIssuer = mb_substr((string) (($t['0010,0021'] ?? '') ?: $issuer), 0, 64);
            $this->dcmtk->run('dcmodify', [
                '-nb', '-ie',
                '-i', '0010,0010='.$ctx->patientName,
                '-i', '0010,0020='.$ctx->patientId,
                '-i', '0010,0021=',
                '-i', '0010,0030='.(string) $ctx->birthDate,
                '-i', '0010,0040='.(string) $ctx->sex,
                // IRWF: el identificador del disco se conserva como «otro ID» con su emisor.
                '-i', '(0010,1002)[0].(0010,0020)='.$origId,
                '-i', '(0010,1002)[0].(0010,0021)='.$origIssuer,
                '-i', '(0010,1002)[0].(0010,0022)=TEXT',
                $copy,
            ]);
            $toSend[] = $copy;
        }

        $result = $this->store->send($toSend);
        $import->fill([
            'status' => MediaImport::SENT,
            'patient_id' => $patient->id,
            'sent_count' => $result['sent'],
            'failed_count' => count($result['failed']),
            'target' => $result['target'],
            'sent_at' => now(),
            'error' => $result['failed'] ? count($result['failed']).' archivo(s) no los aceptó el PACS.' : null,
        ])->save();

        AuditLog::create([
            'user_id' => $userId,
            'action' => 'PACS_MEDIA_IMPORT',
            'description' => 'Estudios previos de un medio externo enviados al PACS',
            'patient_id' => $patient->id,
            'model_type' => MediaImport::class,
            'model_id' => $import->id,
            'new_values' => ['studies' => count($studyUids), 'sent' => $result['sent'], 'failed' => count($result['failed']), 'target' => $result['target']],
        ]);

        // Minimización: los archivos ya están en el PACS; aquí no se guardan copias.
        Storage::disk('local')->deleteDirectory($import->workDir());

        return $import;
    }

    /** Descarta una importación y sus archivos. */
    public function discard(MediaImport $import): void
    {
        Storage::disk('local')->deleteDirectory($import->workDir());
        $import->forceFill(['status' => MediaImport::FAILED, 'error' => 'Descartada por el usuario.', 'bytes' => 0])->save();
    }

    /**
     * Abre los ZIP subidos. El tope de lo descomprimido (el doble del de la importación) se cobra sobre los bytes
     * que de verdad se escriben, con un solo presupuesto para todos los ZIP de la importación: el tamaño que
     * declara cada entrada se puede forjar (revisión de seguridad 2.0, B1).
     *
     * @return list<string>
     */
    private function expandZips(MediaImport $import, string $dir): array
    {
        $files = [];
        $maxFiles = (int) config('medios.import.max_files', 20000);
        // El doble del tope de la importación, sin pasar lo que le queda a la persona y a la instalación (lo de
        // esta importación ya contado se libera: el ZIP se borra al abrirse).
        $limits = UsageLimits::forUserId($import->uploaded_by);
        $budget = new ByteBudget(max(0, min(
            $limits->bytes($limits->importMb) * 2,
            $limits->bytes($limits->importUserMb) - MediaImport::openBytes($import->uploaded_by, $import->id),
            $limits->bytes($limits->importTotalMb) - MediaImport::openBytes(null, $import->id),
        )));
        foreach (File::files($dir) as $f) {
            $path = $f->getPathname();
            $head = (string) file_get_contents($path, length: 4);
            if ($head !== "PK\x03\x04") {
                $files[] = $path;

                continue;
            }
            $zip = new ZipArchive;
            if ($zip->open($path) !== true) {
                $files[] = $path;

                continue;
            }
            try {
                $written = ZipExpander::expand($zip, $budget, max(0, $maxFiles - count($files)), function (int $i, string $name) use ($import, $dir, $f) {
                    if (strcasecmp(basename($name), 'DICOMDIR') === 0) {
                        $import->has_dicomdir = true;
                    }

                    return $dir.'/'.$f->getFilename().'z'.$i;
                }, $dir);
            } finally {
                $zip->close();
            }
            array_push($files, ...array_column($written, 'path'));
            @unlink($path);
        }
        $import->files_count = count($files);

        return $files;
    }

    private static function isoDate(string $da): ?string
    {
        return preg_match('/^(\d{4})(\d{2})(\d{2})$/', trim($da), $m) && $m[1] !== '1900' ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
    }
}
