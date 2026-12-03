<?php

namespace App\Domain\Pacs;

use App\Models\PacsStudy;

/**
 * Lo que el emparejamiento necesita de un estudio de Orthanc: identidad del paciente según el DICOM,
 * fecha, modalidades y descripciones. Se arma desde la API de Orthanc o desde la foto guardada en
 * `pacs_studies` (para reintentar sin volver a Orthanc).
 */
final class DicomStudyData
{
    /**
     * @param  list<string>  $modalities
     * @param  list<string>  $seriesDescriptions
     */
    public function __construct(
        public readonly string $orthancId,
        public readonly string $studyInstanceUid,
        public readonly ?string $patientId,
        public readonly ?string $patientName,
        public readonly ?string $birthDate,
        public readonly ?string $studyDate,
        public readonly array $modalities,
        public readonly ?string $description,
        public readonly array $seriesDescriptions,
        public readonly ?string $accessionNumber,
        public readonly int $seriesCount,
        public readonly int $instancesCount,
        // Equipo que hizo el estudio (serie de imagen principal): identifica la sede cuando el Accession no
        // trae código. Modelo y número de serie salen de una instancia; el AE de origen, de los metadatos.
        public readonly ?string $manufacturer = null,
        public readonly ?string $model = null,
        public readonly ?string $stationName = null,
        public readonly ?string $deviceSerial = null,
        public readonly ?string $sourceAet = null,
    ) {}

    /**
     * Serie de imagen principal: la de más instancias entre las que no son reportes, capturas ni objetos
     * de presentación. Su equipo es el del estudio.
     *
     * @param  list<array>  $series
     */
    public static function mainSeries(array $series): ?array
    {
        $images = array_values(array_filter($series, fn ($s) => is_array($s)
            && ! in_array(strtoupper(trim((string) ($s['MainDicomTags']['Modality'] ?? ''))), DicomModalities::NON_IMAGE, true)));
        usort($images, fn ($a, $b) => count($b['Instances'] ?? []) <=> count($a['Instances'] ?? []));

        return $images[0] ?? null;
    }

    /**
     * @param  array  $study  respuesta de GET /studies/{id}
     * @param  list<array>  $series  respuesta de GET /studies/{id}/series (expandida)
     * @param  array|null  $instanceTags  GET /instances/{id}/simplified-tags de una instancia de la serie principal
     * @param  string|null  $remoteAet  metadato RemoteAET de esa instancia (solo si llegó por red, no adoptada)
     */
    public static function fromOrthanc(array $study, array $series, ?array $instanceTags = null, ?string $remoteAet = null): ?self
    {
        $main = $study['MainDicomTags'] ?? [];
        $patient = $study['PatientMainDicomTags'] ?? [];
        $uid = trim((string) ($main['StudyInstanceUID'] ?? ''));
        if (! preg_match('/^[0-9.]{1,128}$/', $uid) || ! is_string($study['ID'] ?? null)) {
            return null;
        }

        $device = self::mainSeries($series)['MainDicomTags'] ?? [];
        $inst = array_map(fn ($v) => is_scalar($v) ? (string) $v : null, $instanceTags ?? []);
        $modalities = [];
        $descriptions = [];
        $instances = 0;
        foreach ($series as $s) {
            $tags = $s['MainDicomTags'] ?? [];
            $modality = strtoupper(trim((string) ($tags['Modality'] ?? '')));
            if ($modality !== '') {
                $modalities[$modality] = true;
            }
            $desc = trim((string) ($tags['SeriesDescription'] ?? ''));
            if ($desc !== '') {
                $descriptions[$desc] = true;
            }
            $instances += count($s['Instances'] ?? []);
        }

        return new self(
            orthancId: $study['ID'],
            studyInstanceUid: $uid,
            patientId: self::clean($patient['PatientID'] ?? null, 64),
            patientName: self::clean($patient['PatientName'] ?? null, 191),
            birthDate: self::dicomDate($patient['PatientBirthDate'] ?? null),
            studyDate: self::dicomDate($main['StudyDate'] ?? null),
            modalities: array_keys($modalities),
            description: self::clean($main['StudyDescription'] ?? null, 191),
            seriesDescriptions: array_slice(array_keys($descriptions), 0, 60),
            accessionNumber: self::clean($main['AccessionNumber'] ?? null, 64),
            seriesCount: count($series),
            instancesCount: $instances,
            manufacturer: self::clean($device['Manufacturer'] ?? $inst['Manufacturer'] ?? null, 64),
            model: self::clean($inst['ManufacturerModelName'] ?? null, 64),
            stationName: self::clean($device['StationName'] ?? $inst['StationName'] ?? null, 64),
            deviceSerial: self::clean($inst['DeviceSerialNumber'] ?? null, 64),
            sourceAet: self::clean($remoteAet, 16),
        );
    }

    public static function fromSnapshot(PacsStudy $p): self
    {
        return new self(
            orthancId: $p->orthanc_id,
            studyInstanceUid: $p->study_instance_uid,
            patientId: $p->dicom_patient_id,
            patientName: $p->dicom_patient_name,
            birthDate: $p->dicom_birth_date?->toDateString(),
            studyDate: $p->study_date?->toDateString(),
            modalities: $p->modalityList(),
            description: $p->description,
            seriesDescriptions: array_values(array_filter(explode(' | ', (string) $p->series_descriptions))),
            accessionNumber: $p->accession_number,
            seriesCount: (int) $p->series_count,
            instancesCount: (int) $p->instances_count,
            manufacturer: $p->device_manufacturer,
            model: $p->device_model,
            stationName: $p->station_name,
            deviceSerial: $p->device_serial,
            sourceAet: $p->source_aet,
        );
    }

    /** Columnas de `pacs_studies` con la foto DICOM. */
    public function snapshot(): array
    {
        return [
            'study_instance_uid' => $this->studyInstanceUid,
            'dicom_patient_id' => $this->patientId,
            'dicom_patient_name' => $this->patientName,
            'dicom_birth_date' => $this->birthDate,
            'study_date' => $this->studyDate,
            'modalities' => mb_substr(implode('\\', $this->modalities), 0, 64) ?: null,
            'description' => $this->description,
            'series_descriptions' => mb_substr(implode(' | ', $this->seriesDescriptions), 0, 1000) ?: null,
            'accession_number' => $this->accessionNumber,
            'series_count' => $this->seriesCount,
            'instances_count' => $this->instancesCount,
            'device_manufacturer' => $this->manufacturer,
            'device_model' => $this->model,
            'station_name' => $this->stationName,
            'device_serial' => $this->deviceSerial,
            'source_aet' => $this->sourceAet,
        ];
    }

    /** YYYYMMDD → Y-m-d; vacío, inválido o el «sin dato» 1900-01-01 → null. */
    public static function dicomDate(mixed $value): ?string
    {
        $v = preg_replace('/\D/', '', (string) $value);
        if (strlen((string) $v) !== 8) {
            return null;
        }
        [$y, $m, $d] = [(int) substr($v, 0, 4), (int) substr($v, 4, 2), (int) substr($v, 6, 2)];
        if (! checkdate($m, $d, $y) || $y <= 1900) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $y, $m, $d);
    }

    private static function clean(mixed $value, int $max): ?string
    {
        $v = trim((string) $value);

        return $v === '' ? null : mb_substr($v, 0, $max);
    }
}
