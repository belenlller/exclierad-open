<?php

namespace App\Domain\Pacs;

use App\Models\Equipment;
use Illuminate\Support\Collection;

/**
 * ¿Qué equipo del catálogo hizo este estudio DICOM? Lo usa PacsSite cuando el AccessionNumber no trae
 * código de sede. La identidad del equipo es modalidad + fabricante + modelo + (AE Title o estación), y el
 * número de serie si los dos lo traen. Solo participan los equipos que tienen capturado todo eso
 * (Catálogos → DICOM / Worklist), activos o no: un equipo dado de baja sigue identificando su archivo.
 * Nunca se usa InstitutionName.
 */
class EquipmentMatcher
{
    /** @var Collection<int, Equipment>|null */
    private ?Collection $catalog = null;

    /** @return Collection<int, Equipment> equipos que coinciden (puede haber de varias unidades) */
    public function matches(DicomStudyData $d): Collection
    {
        $codes = DicomModalities::appCodes($d->modalities);
        if ($codes === [] || ! self::norm($d->manufacturer) || ! self::norm($d->model)) {
            return collect();
        }

        return $this->catalog()->filter(function (Equipment $e) use ($d, $codes) {
            if (! in_array(strtoupper((string) $e->modality?->code), $codes, true)) {
                return false;
            }
            if (! self::contains($d->manufacturer, $e->manufacturer)) {
                return false;
            }
            // Un visor (Horos, OsiriX…) que guardó una serie derivada deja su nombre como modelo: ahí el modelo no
            // identifica al equipo y deciden la estación y la serie.
            if (! self::contains($d->model, $e->model) && ! self::isViewerSoftware($d->model)) {
                return false;
            }
            $byAet = self::norm($e->ae_title) !== '' && self::norm($e->ae_title) === self::norm($d->sourceAet);
            $byStation = self::norm($e->station_name) !== '' && self::norm($e->station_name) === self::norm($d->stationName);
            if (! $byAet && ! $byStation) {
                return false;
            }

            return self::serial($e->serial_number) === '' || self::serial($d->deviceSerial) === ''
                || self::serial($e->serial_number) === self::serial($d->deviceSerial);
        })->values();
    }

    /** Software de visualización o posproceso que firma como «modelo» las series que genera. */
    private const VIEWER_SOFTWARE = ['horos', 'osirix', 'intellispace', 'radiant', 'weasis'];

    private static function isViewerSoftware(?string $model): bool
    {
        $m = self::norm($model);

        return $m !== '' && collect(self::VIEWER_SOFTWARE)->contains(fn ($v) => str_contains($m, $v));
    }

    /** «08737» = «8737»: el equipo antepone ceros a la serie que el catálogo captura sin ellos. */
    private static function serial(?string $v): string
    {
        $s = self::norm($v);

        return ctype_digit($s) ? (ltrim($s, '0') ?: '0') : $s;
    }

    /** @return Collection<int, Equipment> */
    private function catalog(): Collection
    {
        return $this->catalog ??= Equipment::with('modality:id,code')
            ->whereNotNull('modality_id')->whereNotNull('manufacturer')->whereNotNull('model')
            ->where(fn ($q) => $q->whereNotNull('ae_title')->orWhereNotNull('station_name'))
            ->get(['id', 'branch_id', 'modality_id', 'name', 'manufacturer', 'model', 'ae_title', 'station_name', 'serial_number']);
    }

    /** «Philips Medical Systems» contiene «philips»; «Intera» = «INTERA». */
    private static function contains(?string $dicom, ?string $catalog): bool
    {
        $needle = self::norm($catalog);

        return $needle !== '' && str_contains(self::norm($dicom), $needle);
    }

    private static function norm(?string $v): string
    {
        return mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $v)));
    }
}
