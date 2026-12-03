<?php

namespace App\Domain\Media\Disc;

use App\Domain\Media\Dcmtk;
use App\Domain\Media\NonDicom\Encapsulator;
use App\Domain\Media\NonDicom\ObjectContext;
use App\Models\DiscJob;
use App\Models\PacsStudy;
use App\Models\Patient;
use App\Models\Study;
use App\Services\InterpretationPdfService;
use App\Support\DiskSpace;
use App\Support\UsageLimits;
use App\Support\Zip\ByteBudget;
use App\Support\Zip\ZipExpander;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Arma un disco DICOM (cédula 47-53) con la estructura del perfil IHE PDI:
 *
 *   DICOMDIR                     índice DICOM (dcmmkdir de DCMTK)
 *   DICOM/STnnnnnn/SEnnnnnn/IMnnnnnn   archivos DICOM (nombres ISO 9660 nivel 1, sin extensión)
 *   IHE_PDI/                     visor HTML que abre sin instalar nada, imágenes en baja (JPEG) y en
 *                                resolución completa (PNG sin pérdida, matriz original) e informes en PDF
 *   INDEX.HTM, README.TXT, AUTORUN.INF
 *
 * Las imágenes salen del PACS por GET (OrthancArchive); los informes aprobados se incluyen en PDF y,
 * además, encapsulados en DICOM dentro de su estudio. Al final, una imagen ISO 9660 + Joliet.
 */
class DiscBuilder
{
    /** Clases y modalidades que no se pintan en el visor (no son imagen). */
    private const NON_IMAGE_MODALITIES = ['SR', 'PR', 'KO', 'DOC', 'RTSTRUCT', 'RTPLAN', 'SEG', 'ECG'];

    private const TAGS = [
        '0002,0010', // TransferSyntaxUID
        '0008,0016', // SOPClassUID
        '0008,0018', // SOPInstanceUID
        '0008,0020', // StudyDate
        '0008,0060', // Modality
        '0008,1030', // StudyDescription
        '0008,103E', // SeriesDescription
        '0010,0010', // PatientName
        '0010,0020', // PatientID
        '0020,000D', // StudyInstanceUID
        '0020,000E', // SeriesInstanceUID
        '0020,0011', // SeriesNumber
        '0020,0013', // InstanceNumber
        '0028,0008', // NumberOfFrames
    ];

    public function __construct(
        private readonly Dcmtk $dcmtk,
        private readonly OrthancArchive $archive,
        private readonly InterpretationPdfService $pdf,
        private readonly Encapsulator $encapsulator,
    ) {}

    /**
     * @return array{iso: ?string, staging: string, instances: int, reports: int, bytes: int, label: string}
     */
    public function build(DiscJob $job, bool $makeIso = true): array
    {
        if (! $this->dcmtk->available('dcmmkdir', 'dcmdump', 'dcm2img')) {
            throw new RuntimeException('Falta DCMTK en el servidor (dcmmkdir, dcmdump, dcm2img).');
        }
        $root = Storage::disk((string) config('medios.disc.disk'))->path($job->workDir());
        $staging = $root.'/disco';
        $tmp = $root.'/tmp';
        File::deleteDirectory($staging);
        File::deleteDirectory($tmp);
        File::ensureDirectoryExists($staging.'/DICOM');
        File::ensureDirectoryExists($tmp);

        // 1) Archivos DICOM de cada estudio del PACS. Lo descomprimido se cobra en bytes reales contra el doble de
        // la capacidad del medio (un disco que no cabe se rechaza igual al final) y respeta la reserva de disco.
        $limits = UsageLimits::forUserId($job->requested_by);
        $capacity = $limits->bytes($limits->discCapacityMb);
        $budget = new ByteBudget($capacity * 2, 'Los estudios pesan más de lo que cabe en el medio: divide los estudios en dos discos.');
        $raw = [];
        foreach (PacsStudy::whereIn('id', $job->pacs_study_ids)->get(['id', 'orthanc_id']) as $n => $pacs) {
            DiskSpace::ensure($tmp, $capacity);
            $zip = $tmp."/estudio{$n}.zip";
            $this->archive->download((string) $pacs->orthanc_id, $zip);
            array_push($raw, ...$this->extract($zip, $tmp."/raw{$n}", $budget));
            @unlink($zip);
        }
        $tags = $this->dcmtk->tags($raw, self::TAGS);
        $instances = array_filter($tags, fn ($t) => ($t['0002,0010'] ?? '') !== '' && ($t['0020,000D'] ?? '') !== '');
        if ($instances === []) {
            throw new RuntimeException('Los estudios elegidos no trajeron archivos DICOM del PACS.');
        }

        // 2) Informes aprobados: PDF para leer y PDF encapsulado en DICOM dentro del estudio.
        $reports = [];
        foreach (Study::whereIn('id', $job->report_study_ids ?? [])->orderBy('study_date')->get() as $study) {
            $current = $this->pdf->currentFor($study, approvedOnly: true);
            if ($current->isEmpty()) {
                continue;
            }
            $pdfPath = $tmp.'/informe-'.$study->id.'.pdf';
            file_put_contents($pdfPath, $this->pdf->buildForStudy($study, $current)->output());
            $made = $this->encapsulator->encapsulate($pdfPath, 'application/pdf', ObjectContext::forStudy($study), 'Informe radiológico', $tmp.'/informes-dcm');
            $instances[$made['path']] = $this->dcmtk->tags([$made['path']], self::TAGS)[$made['path']] ?? [];
            $reports[] = ['study' => $study, 'pdf' => $pdfPath, 'uid' => (string) ($instances[$made['path']]['0020,000D'] ?? '')];
        }

        // 3) Árbol DICOM con nombres ISO 9660 y datos del visor.
        $patient = Patient::find($job->patient_id);
        $viewer = $this->layout($instances, $staging, $tmp);
        $this->writeReports($reports, $staging, $viewer);
        $this->writeViewer($staging, $viewer, $patient);

        // 4) DICOMDIR con el perfil que admite las sintaxis presentes.
        $this->dicomdir($staging, array_column($instances, '0002,0010'), 'DISCO_'.str_pad((string) $job->id, 6, '0', STR_PAD_LEFT));

        $label = $this->volumeLabel($job);
        $bytes = $this->dirSize($staging);
        if ($bytes > $capacity) {
            throw new RuntimeException('El disco pesa '.round($bytes / 1048576).' MB y el medio admite '.round($capacity / 1048576).' MB: divide los estudios en dos discos.');
        }
        File::deleteDirectory($tmp);

        $iso = null;
        if ($makeIso) {
            $iso = $root.'/'.$label.'.iso';
            $this->makeIso($staging, $iso, $label);
        }

        return [
            'iso' => $iso,
            'staging' => $staging,
            'instances' => count($instances) - count($reports),
            'reports' => count($reports),
            'bytes' => $bytes,
            'label' => $label,
        ];
    }

    /**
     * Saca cada entrada del ZIP a un nombre propio (los nombres del ZIP no se usan: sin zip-slip), contando los
     * bytes reales contra el presupuesto del disco.
     *
     * @return list<string>
     */
    private function extract(string $zipPath, string $dir, ByteBudget $budget): array
    {
        File::ensureDirectoryExists($dir);
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('El PACS devolvió un archivo que no es ZIP.');
        }
        try {
            $written = ZipExpander::expand($zip, $budget, 100000,
                fn (int $i, string $name) => basename($name) === 'DICOMDIR' ? null : $dir.'/f'.$i, $dir);
        } finally {
            $zip->close();
        }

        return array_column($written, 'path');
    }

    /**
     * Mueve cada instancia a DICOM/STnnnnnn/SEnnnnnn/IMnnnnnn (orden: fecha del estudio, número de serie, número de
     * instancia) y genera sus vistas en baja y en resolución completa.
     *
     * @param  array<string, array<string, string>>  $instances
     */
    private function layout(array $instances, string $staging, string $tmp): array
    {
        $byStudy = [];
        foreach ($instances as $path => $t) {
            $byStudy[$t['0020,000D']][$t['0020,000E'] ?? ''][] = ['path' => $path, 'tags' => $t];
        }
        uasort($byStudy, fn ($a, $b) => strcmp(self::first($a)['0008,0020'] ?? '', self::first($b)['0008,0020'] ?? ''));

        $studies = [];
        $s = 0;
        foreach ($byStudy as $studyUid => $seriesList) {
            $s++;
            uasort($seriesList, fn ($a, $b) => (int) ($a[0]['tags']['0020,0011'] ?? 0) <=> (int) ($b[0]['tags']['0020,0011'] ?? 0));
            $first = self::first($seriesList);
            $studyOut = [
                'uid' => $studyUid,
                'date' => self::date($first['0008,0020'] ?? ''),
                'description' => $first['0008,1030'] ?? '',
                'modalities' => [],
                'series' => [],
                'reports' => [],
            ];
            $e = 0;
            foreach ($seriesList as $items) {
                $e++;
                usort($items, fn ($a, $b) => (int) ($a['tags']['0020,0013'] ?? 0) <=> (int) ($b['tags']['0020,0013'] ?? 0));
                $modality = strtoupper($items[0]['tags']['0008,0060'] ?? '');
                $seriesOut = [
                    'number' => (int) ($items[0]['tags']['0020,0011'] ?? $e),
                    'description' => $items[0]['tags']['0008,103E'] ?? '',
                    'modality' => $modality,
                    'images' => [],
                ];
                $dir = sprintf('DICOM/ST%06d/SE%06d', $s, $e);
                File::ensureDirectoryExists($staging.'/'.$dir);
                $img = sprintf('IHE_PDI/IMG/S%02dE%03d', $s, $e);
                foreach ($items as $i => $item) {
                    $target = sprintf('%s/IM%06d', $dir, $i + 1);
                    rename($item['path'], $staging.'/'.$target);
                    if (in_array($modality, self::NON_IMAGE_MODALITIES, true) || ($item['tags']['0008,0016'] ?? '') === Encapsulator::SOP_VIDEO) {
                        continue;
                    }
                    $views = $this->render($staging.'/'.$target, $staging.'/'.$img, $i + 1);
                    if ($views) {
                        $views['frames'] = max(1, (int) ($item['tags']['0028,0008'] ?? 1));
                        $seriesOut['images'][] = $views;
                    }
                }
                if ($modality !== '') {
                    $studyOut['modalities'][$modality] = true;
                }
                if ($seriesOut['images'] !== []) {
                    $studyOut['series'][] = $seriesOut;
                }
            }
            $studyOut['modalities'] = array_keys($studyOut['modalities']);
            $studies[] = $studyOut;
        }

        return ['studies' => $studies];
    }

    /** Baja (JPEG de 256 px de ancho) y completa (PNG sin pérdida en la matriz original), con la ventana del archivo. */
    private function render(string $dcm, string $dir, int $n): ?array
    {
        File::ensureDirectoryExists($dir);
        $thumb = sprintf('%s/T%04d.JPG', $dir, $n);
        $full = sprintf('%s/F%04d.PNG', $dir, $n);
        $width = (string) config('medios.disc.thumb_width', 256);
        foreach ([['+Wi', '1'], ['+Wm']] as $window) {
            $okFull = $this->dcmtk->run('dcm2img', ['-q', ...$window, '+on', $dcm, $full], mustSucceed: false)->successful();
            $okThumb = $okFull && $this->dcmtk->run('dcm2img', ['-q', ...$window, '+Sxv', $width, '+oj', '+Jq', '85', $dcm, $thumb], mustSucceed: false)->successful();
            if ($okFull && $okThumb) {
                $base = strlen(dirname($dir, 2)) + 1; // relativo a IHE_PDI/

                return ['thumb' => substr($thumb, $base), 'full' => substr($full, $base)];
            }
        }
        @unlink($full);
        @unlink($thumb);

        return null;
    }

    private function writeReports(array $reports, string $staging, array &$viewer): void
    {
        if ($reports === []) {
            return;
        }
        File::ensureDirectoryExists($staging.'/IHE_PDI/INFORMES');
        foreach ($reports as $i => $r) {
            $name = sprintf('INFORMES/INF%05d.PDF', $i + 1);
            copy($r['pdf'], $staging.'/IHE_PDI/'.$name);
            $entry = [
                'file' => $name,
                'title' => 'Informe del '.($r['study']->study_date?->format('d/m/Y') ?? 'estudio').' · folio '.$r['study']->id,
            ];
            $attached = false;
            foreach ($viewer['studies'] as &$st) {
                if ($st['uid'] === $r['uid'] || in_array($st['uid'], $r['study']->pacsUids(), true)) {
                    $st['reports'][] = $entry;
                    $attached = true;
                    break;
                }
            }
            unset($st);
            if (! $attached) {
                $viewer['loose_reports'][] = $entry;
            }
        }
    }

    private function writeViewer(string $staging, array $viewer, ?Patient $patient): void
    {
        $src = resource_path('disc-viewer');
        File::ensureDirectoryExists($staging.'/IHE_PDI');
        foreach (['INDEX.HTM', 'VIEWER.JS', 'VIEWER.CSS'] as $f) {
            copy($src.'/'.$f, $staging.'/IHE_PDI/'.$f);
        }
        copy($src.'/ROOT.HTM', $staging.'/INDEX.HTM');

        $data = [
            'institution' => (string) brand('clinic_name'),
            'product' => (string) brand('product'),
            'generated' => now()->format('d/m/Y H:i'),
            'patient' => [
                'name' => $patient?->full_name ?? '',
                'id' => (string) ($patient?->id ?? ''),
                'birth' => $patient?->birth_date && $patient->birth_date->format('Y-m-d') !== '1900-01-01' ? $patient->birth_date->format('d/m/Y') : '',
            ],
            'studies' => $viewer['studies'],
            'loose_reports' => $viewer['loose_reports'] ?? [],
        ];
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
        file_put_contents($staging.'/IHE_PDI/DATA.JS', "window.DISC = {$json};\n");

        $institution = self::ascii((string) brand('clinic_name'));
        file_put_contents($staging.'/README.TXT', implode("\r\n", [
            'Disco de imagenes medicas DICOM',
            $institution,
            '',
            'Contenido:',
            '  DICOMDIR      indice DICOM del disco (PS3.10, perfil de intercambio general)',
            '  DICOM\\        estudios en formato DICOM, legibles por cualquier visor DICOM',
            '  IHE_PDI\\      visor que abre en el navegador, sin instalar nada (INDEX.HTM)',
            '  INDEX.HTM     abre el visor',
            '',
            'Para ver las imagenes: abra INDEX.HTM con cualquier navegador (Edge, Chrome, Firefox, Safari).',
            'En Windows el disco ofrece abrirlo al insertarlo (AUTORUN.INF).',
            'El visor muestra cada imagen en baja resolucion y en resolucion completa, y los informes en PDF.',
            'El informe firmado es el documento diagnostico; el visor es para consulta.',
            '',
            'Generado: '.now()->format('Y-m-d H:i'),
        ])."\r\n");
        file_put_contents($staging.'/AUTORUN.INF', "[autorun]\r\nshellexecute=INDEX.HTM\r\nlabel=".mb_substr($institution ?: 'Estudios DICOM', 0, 32)."\r\naction=Ver estudios del paciente\r\n");
    }

    /** dcmmkdir con el perfil más compatible que admita lo que trae el disco. */
    private function dicomdir(string $staging, array $syntaxes, string $fileSetId): void
    {
        $syntaxes = array_unique($syntaxes);
        $uncompressed = ['1.2.840.10008.1.2.1'];
        $jpeg = ['1.2.840.10008.1.2.4.50', '1.2.840.10008.1.2.4.51', '1.2.840.10008.1.2.4.57', '1.2.840.10008.1.2.4.70'];
        $j2k = ['1.2.840.10008.1.2.4.90', '1.2.840.10008.1.2.4.91'];
        $args = match (true) {
            array_diff($syntaxes, $uncompressed) === [] => ['-Pgp'],
            array_diff($syntaxes, [...$uncompressed, ...$jpeg]) === [] => ['-Pdv'],
            array_diff($syntaxes, [...$uncompressed, ...$j2k]) === [] => ['-Pd2'],
            // Mezcla (p. ej. video o implícita): perfil general sin rechazar sintaxis; lo anota README.
            default => ['-Pgp', '-Nxc'],
        };
        File::delete($staging.'/DICOMDIR');
        $result = $this->dcmtk->run('dcmmkdir', [...$args, '+I', '+r', '+F', $fileSetId, '+id', '.', '+D', 'DICOMDIR', 'DICOM'], cwd: $staging, mustSucceed: false);
        // dcmmkdir puede salir con 0 sin crear nada («no good files»): se comprueba el archivo.
        if (! is_file($staging.'/DICOMDIR')) {
            throw new RuntimeException('dcmmkdir no creó el DICOMDIR: '.mb_substr(trim($result->errorOutput()), 0, 300));
        }
    }

    private function makeIso(string $staging, string $iso, string $label): void
    {
        File::delete($iso);
        if (is_executable('/usr/bin/hdiutil')) {
            $cmd = ['/usr/bin/hdiutil', 'makehybrid', '-quiet', '-iso', '-joliet', '-default-volume-name', $label, '-o', $iso, $staging];
        } elseif ($bin = $this->which(['xorriso', 'mkisofs', 'genisoimage'])) {
            $cmd = str_ends_with($bin, 'xorriso')
                ? [$bin, '-as', 'mkisofs', '-quiet', '-J', '-V', $label, '-o', $iso, $staging]
                : [$bin, '-quiet', '-J', '-V', $label, '-o', $iso, $staging];
        } else {
            throw new RuntimeException('No hay herramienta para crear la imagen ISO (hdiutil, xorriso o mkisofs).');
        }
        $result = Process::timeout(1800)->run($cmd);
        if (! $result->successful() || ! is_file($iso)) {
            throw new RuntimeException('No se pudo crear la imagen ISO: '.mb_substr(trim($result->errorOutput()), 0, 300));
        }
    }

    private function which(array $names): ?string
    {
        foreach ($names as $n) {
            foreach (['/opt/homebrew/bin', '/usr/local/bin', '/usr/bin'] as $dir) {
                if (is_executable("{$dir}/{$n}")) {
                    return "{$dir}/{$n}";
                }
            }
        }

        return null;
    }

    /** Etiqueta de volumen ISO 9660: mayúsculas, dígitos y guion bajo, 32 como máximo. */
    private function volumeLabel(DiscJob $job): string
    {
        return $job->volume_label ?: 'ESTUDIOS_'.now()->format('Ymd').'_'.str_pad((string) $job->id, 5, '0', STR_PAD_LEFT);
    }

    private function dirSize(string $dir): int
    {
        $total = 0;
        foreach (File::allFiles($dir) as $f) {
            $total += $f->getSize();
        }

        return $total;
    }

    private static function first(array $grouped): array
    {
        $series = reset($grouped);

        return $series[0]['tags'] ?? [];
    }

    private static function date(string $da): string
    {
        return preg_match('/^(\d{4})(\d{2})(\d{2})$/', $da, $m) ? "{$m[3]}/{$m[2]}/{$m[1]}" : '';
    }

    private static function ascii(string $s): string
    {
        $t = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);

        return trim(preg_replace('/[^\x20-\x7e]/', '', $t === false ? $s : $t));
    }
}
