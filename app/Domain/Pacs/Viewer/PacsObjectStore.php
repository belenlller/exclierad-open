<?php

declare(strict_types=1);

namespace App\Domain\Pacs\Viewer;

use App\Domain\Clinical\Services\LocalDicomService;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Dónde viven los objetos que crea el visor y las imágenes originales:
 *  - estudios del PACS: Orthanc. Lectura con el usuario de solo lectura de siempre (`services.pacs`); escritura
 *    (solo `POST /instances`) con un usuario aparte (`viewer.pacs_write`), que si falta deja la escritura
 *    apagada con un 503 que lo dice;
 *  - estudios cargados como ZIP a la app: carpeta `viewer.local_objects_path/<StudyInstanceUID>/`.
 */
final class PacsObjectStore
{
    public function __construct(private readonly Dcmtk $dcmtk) {}

    public function canWrite(ViewerStudy $study): bool
    {
        return $study->source === 'local' || (string) config('viewer.pacs_write.password') !== '';
    }

    /** @return array{stored_in: string, id: string} */
    public function store(ViewerStudy $study, string $file): array
    {
        if ($study->source === 'local') {
            $dir = $this->localDir($study->uid);
            if (! is_dir($dir)) {
                mkdir($dir, 0750, true);
            }
            $name = basename($file);
            copy($file, $dir.'/'.$name);

            return ['stored_in' => 'local', 'id' => $name];
        }

        if (! $this->canWrite($study)) {
            throw new ViewerObjectException('El PACS no tiene configurada la escritura del visor (PACS_ORTHANC_WRITE_USER y PACS_ORTHANC_WRITE_PASSWORD).', 503);
        }
        $resp = Http::withBasicAuth((string) config('viewer.pacs_write.user'), (string) config('viewer.pacs_write.password'))
            ->timeout(30)
            ->withBody((string) file_get_contents($file), 'application/dicom')
            ->post($this->url('instances'));
        if (! $resp->successful()) {
            throw new ViewerObjectException('Orthanc rechazó el objeto ('.$resp->status().').', 502);
        }

        return ['stored_in' => 'pacs', 'id' => (string) ($resp->json('ID') ?? '')];
    }

    /**
     * Archivos de los GSPS y KO del estudio (rutas temporales para los del PACS).
     *
     * @return list<string>
     */
    public function objectFiles(ViewerStudy $study, string $tmpDir): array
    {
        if ($study->source === 'local') {
            return array_values(glob($this->localDir($study->uid).'/*.dcm') ?: []);
        }
        if (! $this->readConfigured()) {
            return [];
        }

        $files = [];
        foreach (['PR', 'KO'] as $modality) {
            $series = $this->read()->post($this->url('tools/find'), [
                'Level' => 'Series', 'Expand' => true,
                'Query' => ['StudyInstanceUID' => $study->uid, 'Modality' => $modality],
            ]);
            foreach ($series->successful() ? (array) $series->json() : [] as $s) {
                foreach ((array) ($s['Instances'] ?? []) as $id) {
                    if (! is_string($id) || ! preg_match('/^[0-9a-f-]{20,64}$/', $id)) {
                        continue;
                    }
                    $file = $this->read()->get($this->url("instances/{$id}/file"));
                    if ($file->successful()) {
                        $path = $tmpDir.'/'.$id.'.dcm';
                        file_put_contents($path, $file->body());
                        $files[] = $path;
                    }
                }
            }
        }

        return $files;
    }

    /** Ruta del archivo original de una imagen (temporal si viene de Orthanc). */
    public function originalFile(ViewerStudy $study, string $series, string $sop, string $tmpDir): ?string
    {
        if ($study->source === 'local') {
            return app(LocalDicomService::class)->getInstanceFilePath((string) $study->localUid, $series, $sop);
        }
        if (! $this->readConfigured()) {
            return null;
        }
        $found = $this->read()->post($this->url('tools/find'), [
            'Level' => 'Instance',
            'Query' => ['StudyInstanceUID' => $study->uid, 'SeriesInstanceUID' => $series, 'SOPInstanceUID' => $sop],
        ]);
        $id = $found->successful() ? ($found->json()[0] ?? null) : null;
        if (! is_string($id) || ! preg_match('/^[0-9a-f-]{20,64}$/', $id)) {
            return null;
        }
        $file = $this->read()->get($this->url("instances/{$id}/file"));
        if (! $file->successful()) {
            return null;
        }
        $path = $tmpDir.'/'.$sop.'.dcm';
        file_put_contents($path, $file->body());

        return $path;
    }

    /** @return array<string, string|null>|null */
    public function orthancStudyHeader(string $uid): ?array
    {
        if (! $this->readConfigured()) {
            return null;
        }
        $resp = $this->read()->post($this->url('tools/find'), ['Level' => 'Study', 'Expand' => true, 'Query' => ['StudyInstanceUID' => $uid]]);
        $s = $resp->successful() ? ($resp->json()[0] ?? null) : null;
        if (! is_array($s)) {
            return null;
        }
        $m = (array) ($s['MainDicomTags'] ?? []);
        $p = (array) ($s['PatientMainDicomTags'] ?? []);

        return [
            'patient_name' => $p['PatientName'] ?? '',
            'patient_id' => $p['PatientID'] ?? '',
            'patient_birth_date' => $p['PatientBirthDate'] ?? '',
            'patient_sex' => $p['PatientSex'] ?? '',
            'study_date' => $m['StudyDate'] ?? '',
            'study_time' => $m['StudyTime'] ?? '',
            'accession' => $m['AccessionNumber'] ?? '',
            'study_id' => $m['StudyID'] ?? '',
            'referring' => $m['ReferringPhysicianName'] ?? '',
            'description' => $m['StudyDescription'] ?? '',
        ];
    }

    /** Paciente y estudio desde una imagen del ZIP, con dcm2json de DCMTK. @return array<string, string|null> */
    public function headerFromFile(string $path): array
    {
        $ds = json_decode($this->dcmtk->mustRun('dcm2json', [$path])->output(), true) ?: [];
        $v = function (string $tag) use ($ds): string {
            $x = $ds[$tag]['Value'][0] ?? '';

            return is_array($x) ? (string) ($x['Alphabetic'] ?? '') : (string) $x;
        };

        return [
            'patient_name' => $v('00100010'),
            'patient_id' => $v('00100020'),
            'patient_birth_date' => $v('00100030'),
            'patient_sex' => $v('00100040'),
            'study_date' => $v('00080020'),
            'study_time' => $v('00080030'),
            'accession' => $v('00080050'),
            'study_id' => $v('00200010'),
            'referring' => $v('00080090'),
            'description' => $v('00081030'),
        ];
    }

    public function localDir(string $studyUid): string
    {
        return rtrim((string) config('viewer.local_objects_path'), '/').'/'.$studyUid;
    }

    private function readConfigured(): bool
    {
        return (string) config('services.pacs.password') !== '';
    }

    private function read(): PendingRequest
    {
        return Http::withBasicAuth((string) config('services.pacs.user'), (string) config('services.pacs.password'))->timeout(30);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('services.pacs.base_url'), '/').'/'.ltrim($path, '/');
    }
}
