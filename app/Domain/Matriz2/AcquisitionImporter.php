<?php

namespace App\Domain\Matriz2;

use App\Domain\Pacs\Dimse\DicomCodec;
use App\Domain\Pacs\OrthancClient;
use App\Models\PacsStudy;
use App\Models\Study;
use App\Models\StudyAcquisition;

/**
 * Datos de la adquisición desde la modalidad (matriz 2, renglones 47 y 48). Dos fuentes:
 *
 *  - Cabeceras DICOM (Orthanc, solo lectura): una instancia por serie. Tensión, corriente, exposición, filtro,
 *    foco, producto dosis-área, dosis incidente, CTDIvol, región, bobinas y secuencias de RM, transductor. De las
 *    series SR (reporte estructurado: mediciones de ultrasonido, reporte de dosis) salen las mediciones con su
 *    unidad y, si es reporte de dosis, el DLP.
 *  - MPPS de la modalidad (N-SET COMPLETED): módulo de dosis (tiempo de fluoroscopía, dosis incidente,
 *    producto dosis-área y cada exposición) e insumos (Billing Supplies and Devices).
 *
 * Nunca pisa lo que se capturó a mano: solo llena campos vacíos y reemplaza mediciones e insumos importados.
 */
class AcquisitionImporter
{
    public function __construct(private readonly OrthancClient $orthanc) {}

    /** Importa de las cabeceras DICOM del PACS. @return array{imported: bool, fields: int, measurements: int, message: string} */
    public function fromPacs(Study $study, ?int $userId = null): array
    {
        if (! $this->orthanc->configured()) {
            return ['imported' => false, 'fields' => 0, 'measurements' => 0, 'message' => 'El PACS no está configurado en esta instalación.'];
        }
        $ids = PacsStudy::whereIn('study_instance_uid', $study->pacsUids())->whereNotNull('orthanc_id')->pluck('orthanc_id');
        if ($ids->isEmpty()) {
            return ['imported' => false, 'fields' => 0, 'measurements' => 0, 'message' => 'El estudio no tiene imágenes ligadas en el PACS.'];
        }
        $samples = [];
        foreach ($ids as $id) {
            $samples = [...$samples, ...$this->orthanc->seriesSamples((string) $id)];
        }
        $parsed = self::fromTags($samples);

        return $this->store($study, $parsed['fields'], $parsed['measurements'], null, 'dicom', $userId);
    }

    /** Importa del MPPS COMPLETED (dataset de DicomCodec). */
    public function fromMpps(Study $study, array $dataset): void
    {
        $fields = [];
        $set = function (string $key, ?string $value) use (&$fields) {
            if ($value !== null && trim($value) !== '' && ! isset($fields[$key])) {
                $fields[$key] = trim($value);
            }
        };
        $set('fluoro_time_s', DicomCodec::str($dataset, '00400300'));
        $set('entrance_dose_mgy', $this->dGyToMgy(DicomCodec::str($dataset, '00400302')));
        $set('dap', DicomCodec::str($dataset, '0018115E'));
        foreach (DicomCodec::items($dataset, '0040030E') as $exposure) {
            $set('kvp', DicomCodec::str($exposure, '00180060'));
            $ua = DicomCodec::str($exposure, '00188151');
            $set('tube_current_ma', is_numeric($ua) ? (string) round(((float) $ua) / 1000, 2) : null);
            $set('filter', DicomCodec::str($exposure, '00181160') ?? DicomCodec::str($exposure, '00187050'));
            $set('entrance_dose_mgy', DicomCodec::str($exposure, '00408302'));
        }
        $supplies = [];
        foreach (DicomCodec::items($dataset, '00400320') as $item) {
            $billing = DicomCodec::items($item, '00400296')[0] ?? [];
            $quantity = DicomCodec::items($item, '00400293')[0] ?? [];
            $unit = DicomCodec::items($quantity, '00400295')[0] ?? [];
            $name = DicomCodec::str($billing, '00080104') ?? DicomCodec::str($billing, '00080100');
            if ($name) {
                $supplies[] = ['name' => mb_substr($name, 0, 120), 'quantity' => DicomCodec::str($quantity, '00400294'),
                    'unit' => DicomCodec::str($unit, '00080104') ?? DicomCodec::str($unit, '00080100')];
            }
        }
        if ($fields !== [] || $supplies !== []) {
            $this->store($study, $fields, null, $supplies, 'mpps', null);
        }
    }

    /**
     * Campos y mediciones a partir de etiquetas simplificadas de Orthanc (una muestra por serie).
     *
     * @param  list<array{modality: string, tags: array}>  $samples
     * @return array{fields: array<string, string>, measurements: list<array{name: string, value: string, unit: ?string}>}
     */
    public static function fromTags(array $samples): array
    {
        $fields = [];
        $set = function (string $key, mixed $value) use (&$fields) {
            if (is_array($value)) {
                $value = implode(', ', array_filter($value, 'is_scalar'));
            }
            $value = is_scalar($value) ? trim((string) $value) : '';
            if ($value !== '' && ! isset($fields[$key])) {
                $fields[$key] = mb_substr($value, 0, 255);
            }
        };
        $sequences = [];
        $measurements = [];
        foreach ($samples as $sample) {
            $t = $sample['tags'] ?? [];
            if (strtoupper((string) ($sample['modality'] ?? '')) === 'SR') {
                foreach (self::srNumbers($t['ContentSequence'] ?? []) as $m) {
                    $measurements[] = $m;
                    if (stripos($m['name'], 'DLP') !== false) {
                        $set('dlp_mgycm', $m['value']);
                    }
                    if (stripos($m['name'], 'CTDIvol') !== false) {
                        $set('ctdivol_mgy', $m['value']);
                    }
                }

                continue;
            }
            $set('kvp', $t['KVP'] ?? null);
            $set('tube_current_ma', $t['XRayTubeCurrent'] ?? null);
            $set('exposure_mas', $t['Exposure'] ?? null);
            $set('filter', $t['FilterType'] ?? ($t['FilterMaterial'] ?? null));
            $set('focal_spot', $t['FocalSpots'] ?? null);
            $set('dap', $t['ImageAndFluoroscopyAreaDoseProduct'] ?? null);
            $set('entrance_dose_mgy', $t['EntranceDoseInmGy'] ?? null);
            $set('ctdivol_mgy', $t['CTDIvol'] ?? null);
            $set('body_part', $t['BodyPartExamined'] ?? null);
            $set('mr_coils', $t['ReceiveCoilName'] ?? ($t['TransmitCoilName'] ?? null));
            $set('transducer', $t['TransducerData'] ?? ($t['TransducerType'] ?? null));
            foreach (['SequenceName', 'ScanningSequence', 'SeriesDescription'] as $k) {
                if (strtoupper((string) ($sample['modality'] ?? '')) === 'MR' && ! empty($t[$k]) && is_string($t[$k])) {
                    $sequences[] = trim($t[$k]);
                    break;
                }
            }
            if (strtoupper((string) ($sample['modality'] ?? '')) === 'MR') {
                $set('mr_weighting', self::weighting($t));
            }
        }
        if ($sequences !== []) {
            $set('mr_sequences', implode(', ', array_values(array_unique($sequences))));
        }

        return ['fields' => $fields, 'measurements' => array_slice($measurements, 0, 200)];
    }

    /** Mediciones numéricas (ValueType NUM) del árbol de contenido de un SR. */
    private static function srNumbers(mixed $items, int $depth = 0): array
    {
        if (! is_array($items) || $depth > 8) {
            return [];
        }
        $out = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (($item['ValueType'] ?? null) === 'NUM') {
                $name = $item['ConceptNameCodeSequence'][0]['CodeMeaning'] ?? null;
                $mv = $item['MeasuredValueSequence'][0] ?? [];
                $value = $mv['NumericValue'] ?? null;
                if ($name && $value !== null && $value !== '') {
                    $out[] = ['name' => mb_substr((string) $name, 0, 120), 'value' => (string) $value,
                        'unit' => $mv['MeasurementUnitsCodeSequence'][0]['CodeValue'] ?? null];
                }
            }
            $out = [...$out, ...self::srNumbers($item['ContentSequence'] ?? [], $depth + 1)];
        }

        return $out;
    }

    /** Ponderación de RM aproximada por TR y TE (solo si la cabecera los trae). */
    private static function weighting(array $t): ?string
    {
        $tr = is_numeric($t['RepetitionTime'] ?? null) ? (float) $t['RepetitionTime'] : null;
        $te = is_numeric($t['EchoTime'] ?? null) ? (float) $t['EchoTime'] : null;
        if ($tr === null || $te === null) {
            return null;
        }

        return match (true) {
            $tr < 800 && $te < 30 => 'T1 (TR '.round($tr).' ms, TE '.round($te).' ms)',
            $tr > 2000 && $te > 80 => 'T2 (TR '.round($tr).' ms, TE '.round($te).' ms)',
            $tr > 2000 && $te < 30 => 'DP (TR '.round($tr).' ms, TE '.round($te).' ms)',
            default => 'TR '.round($tr).' ms, TE '.round($te).' ms',
        };
    }

    /** MPPS Entrance Dose (0040,0302) viene en dGy. */
    private function dGyToMgy(?string $dGy): ?string
    {
        return is_numeric($dGy) ? (string) round(((float) $dGy) * 100, 3) : null;
    }

    /** @return array{imported: bool, fields: int, measurements: int, message: string} */
    private function store(Study $study, array $fields, ?array $measurements, ?array $supplies, string $source, ?int $userId): array
    {
        $acq = StudyAcquisition::firstOrNew(['study_id' => $study->id]);
        $filled = 0;
        foreach ($fields as $key => $value) {
            if (array_key_exists($key, StudyAcquisition::FIELDS) && ($acq->{$key} === null || $acq->{$key} === '')) {
                $acq->{$key} = $value;
                $filled++;
            }
        }
        if ($measurements !== null && $measurements !== []) {
            $acq->measurements = $measurements;
        }
        if ($supplies !== null && $supplies !== []) {
            $acq->supplies = $supplies;
        }
        $acq->source = $acq->exists && $acq->source !== $source ? $acq->source.'+'.$source : $source;
        $acq->source = mb_substr($acq->source, 0, 20);
        $acq->imported_at = now();
        $acq->updated_by = $userId ?? $acq->updated_by;
        $acq->save();

        $count = count($measurements ?? []);

        return ['imported' => $filled > 0 || $count > 0, 'fields' => $filled, 'measurements' => $count,
            'message' => $filled || $count ? "Se importaron {$filled} datos y {$count} mediciones de la modalidad." : 'La modalidad no trae datos nuevos para este estudio.'];
    }
}
