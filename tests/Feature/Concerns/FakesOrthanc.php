<?php

namespace Tests\Feature\Concerns;

use App\Models\Modality;
use App\Models\Patient;
use App\Models\Study;
use App\Models\StudyType;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/**
 * Orthanc simulado con Http::fake: API REST de solo lectura (/changes, /studies, /series, /rendered) y
 * DICOMweb mínimo. Todo es ficticio. Cualquier método que no sea GET (salvo /tools/find, que la app no usa)
 * responde 405 para que las pruebas puedan afirmar que nunca se escribe en el PACS.
 */
trait FakesOrthanc
{
    /** @var array<string, array{study: array, series: list<array>}> */
    protected array $orthancStudies = [];

    /** @var list<array{ChangeType: string, ID: string, ResourceType: string, Seq: int}> */
    protected array $orthancChanges = [];

    protected int $orthancSeq = 0;

    /** @var array<string, array{tags: array<string, string>, aet: ?string}> etiquetas y AE de origen por instancia */
    protected array $orthancInstances = [];

    /** Cuerpo crudo de DICOMweb (metadata, QIDO) por ruta; null = la respuesta mínima de siempre. */
    protected ?\Closure $orthancDicomWebBody = null;

    protected function setUpOrthanc(): void
    {
        config([
            'services.pacs.base_url' => 'http://127.0.0.1:8042',
            'services.pacs.user' => 'app-lectura',
            'services.pacs.password' => 'orthanc-secreto-de-prueba',
            'services.pacs.viewer_secret' => 'secreto-hmac-de-prueba',
        ]);

        Http::fake(fn (HttpRequest $r) => $this->orthancRespond($r));
    }

    /**
     * Da de alta un estudio en el Orthanc simulado y su cambio StableStudy. Devuelve el ID de Orthanc.
     *
     * Equipo (opcional): `manufacturer` y `station` van en las series; `model` y `serial` en las etiquetas de la
     * instancia; `aet` es el metadato RemoteAET.
     *
     * @param  array{uid: string, patient_id?: ?string, name?: ?string, dob?: ?string, date?: ?string, modalities?: list<string>, description?: ?string, series?: list<string>, accession?: string, manufacturer?: string, model?: string, station?: string, serial?: string, aet?: string}  $o
     */
    protected function orthancStudy(array $o): string
    {
        $id = self::orthancId($o['uid']);
        $modalities = $o['modalities'] ?? ['MR'];
        $seriesDescs = $o['series'] ?? ['Serie 1'];
        $series = [];
        foreach ($seriesDescs as $i => $desc) {
            $series[] = [
                'ID' => self::orthancId($o['uid'].'.s'.$i),
                'MainDicomTags' => array_filter([
                    'Modality' => $modalities[$i % count($modalities)],
                    'SeriesDescription' => $desc,
                    'SeriesNumber' => (string) ($i + 1),
                    'SeriesInstanceUID' => $o['uid'].'.'.($i + 1),
                    'Manufacturer' => $o['manufacturer'] ?? null,
                    'StationName' => $o['station'] ?? null,
                ], fn ($v) => $v !== null),
                'Instances' => [self::orthancId($o['uid'].'.s'.$i.'.i0'), self::orthancId($o['uid'].'.s'.$i.'.i1')],
            ];
        }
        $this->orthancStudies[$id] = [
            'study' => [
                'ID' => $id,
                'Type' => 'Study',
                'IsStable' => true,
                'MainDicomTags' => array_filter([
                    'StudyInstanceUID' => $o['uid'],
                    'StudyDate' => $o['date'] ?? '20230510',
                    'StudyDescription' => $o['description'] ?? null,
                    'AccessionNumber' => $o['accession'] ?? '',
                ], fn ($v) => $v !== null),
                'PatientMainDicomTags' => array_filter([
                    'PatientID' => $o['patient_id'] ?? null,
                    'PatientName' => $o['name'] ?? null,
                    'PatientBirthDate' => $o['dob'] ?? null,
                ], fn ($v) => $v !== null),
                'Series' => array_column($series, 'ID'),
            ],
            'series' => $series,
        ];
        foreach ($series as $s) {
            foreach ($s['Instances'] as $instanceId) {
                $this->orthancInstances[$instanceId] = [
                    'tags' => array_filter([
                        'Manufacturer' => $o['manufacturer'] ?? null,
                        'ManufacturerModelName' => $o['model'] ?? null,
                        'StationName' => $o['station'] ?? null,
                        'DeviceSerialNumber' => $o['serial'] ?? null,
                        'PatientName' => $o['name'] ?? null,
                    ], fn ($v) => $v !== null),
                    'aet' => $o['aet'] ?? null,
                ];
            }
        }
        $this->orthancChanges[] = ['ChangeType' => 'NewStudy', 'ID' => $id, 'ResourceType' => 'Study', 'Seq' => ++$this->orthancSeq, 'Date' => '20261024T0100'.sprintf('%02d', $this->orthancSeq % 60)];
        $this->orthancChanges[] = ['ChangeType' => 'StableStudy', 'ID' => $id, 'ResourceType' => 'Study', 'Seq' => ++$this->orthancSeq, 'Date' => '20261024T0100'.sprintf('%02d', $this->orthancSeq % 60)];

        return $id;
    }

    /** Orthanc nombra los recursos con un SHA-1 en cinco grupos de 8. */
    protected static function orthancId(string $seed): string
    {
        return implode('-', str_split(sha1($seed), 8));
    }

    /** Un tipo de estudio con su modalidad del catálogo (RM, US, TC…). */
    protected function studyTypeFor(string $code, string $name): StudyType
    {
        $modality = Modality::firstOrCreate(['code' => $code], ['name' => $code]);

        return StudyType::create(['modality_id' => $modality->id, 'name' => $name]);
    }

    /** Estudio de la app de ese paciente, ese día y con esos servicios. */
    protected function appStudy(Patient $patient, string $date, array $types, array $attrs = []): Study
    {
        $study = $this->study($patient, $attrs + ['study_date' => $date.' 09:30:00']);
        $study->studyTypes()->sync(collect($types)->pluck('id')->all());

        return $study->fresh();
    }

    private function orthancRespond(HttpRequest $r)
    {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        if ($r->method() !== 'GET') {
            return Http::response(['error' => 'solo lectura'], 405);
        }

        if ($path === '/changes') {
            if (array_key_exists('last', $q)) {
                return Http::response(['Changes' => [], 'Done' => true, 'Last' => $this->orthancSeq]);
            }
            $since = (int) ($q['since'] ?? 0);
            $limit = (int) ($q['limit'] ?? 100);
            $page = array_values(array_filter($this->orthancChanges, fn ($c) => $c['Seq'] > $since));
            $slice = array_slice($page, 0, $limit);

            return Http::response([
                'Changes' => $slice,
                'Done' => count($page) <= $limit,
                'Last' => $slice ? end($slice)['Seq'] : $this->orthancSeq,
            ]);
        }

        if ($path === '/studies') {
            return Http::response(array_slice(array_keys($this->orthancStudies), (int) ($q['since'] ?? 0), (int) ($q['limit'] ?? 100)));
        }

        if (preg_match('#^/studies/([0-9a-f-]+)$#', $path, $m)) {
            return isset($this->orthancStudies[$m[1]]) ? Http::response($this->orthancStudies[$m[1]]['study']) : Http::response([], 404);
        }

        if (preg_match('#^/studies/([0-9a-f-]+)/series$#', $path, $m)) {
            return isset($this->orthancStudies[$m[1]]) ? Http::response($this->orthancStudies[$m[1]]['series']) : Http::response([], 404);
        }

        if (preg_match('#^/instances/([0-9a-f-]+)/simplified-tags$#', $path, $m)) {
            return isset($this->orthancInstances[$m[1]]) ? Http::response($this->orthancInstances[$m[1]]['tags']) : Http::response([], 404);
        }

        if (preg_match('#^/instances/([0-9a-f-]+)/metadata/RemoteAET$#', $path, $m)) {
            $aet = $this->orthancInstances[$m[1]]['aet'] ?? null;

            return $aet !== null ? Http::response($aet, 200, ['Content-Type' => 'text/plain']) : Http::response('', 404);
        }

        if (preg_match('#^/instances/[0-9a-f-]+/rendered$#', $path)) {
            return Http::response("\xFF\xD8\xFFminiatura-ficticia", 200, ['Content-Type' => 'image/jpeg']);
        }

        if (preg_match('#^/dicom-web/studies/([0-9.]+)/series/([0-9.]+)/instances/([0-9.]+)/bulk/#', $path)) {
            return Http::response('%PDF-ficticio', 200, ['Content-Type' => 'application/pdf']);
        }

        if (str_starts_with($path, '/dicom-web/') && $this->orthancDicomWebBody
            && ($raw = ($this->orthancDicomWebBody)($path)) !== null) {
            return Http::response($raw, 200, ['Content-Type' => 'application/dicom+json']);
        }

        if (preg_match('#^/dicom-web/studies/([0-9.]+)#', $path, $m)) {
            return Http::response([[
                '0020000D' => ['vr' => 'UI', 'Value' => [$m[1]]],
                '00420011' => ['vr' => 'OB', 'BulkDataURI' => "http://127.0.0.1:8042/dicom-web/studies/{$m[1]}/series/1.2/instances/1.2.3/bulk/00420011"],
            ]], 200, ['Content-Type' => 'application/dicom+json']);
        }

        if (str_starts_with($path, '/dicom-web/')) {
            return Http::response([], 200, ['Content-Type' => 'application/dicom+json']);
        }

        return Http::response([], 404);
    }
}
