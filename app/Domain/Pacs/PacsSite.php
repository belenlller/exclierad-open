<?php

namespace App\Domain\Pacs;

use App\Models\Branch;

/**
 * Sede de un estudio DICOM, leída del código del AccessionNumber («ABC-12345-6»). Nunca de
 * InstitutionName: los equipos de una sede pueden llevar rótulos de otra.
 *
 *  - Código de una unidad (Catálogos → Unidades, `pacs_codes`) → solo se liga contra esa unidad.
 *  - Código que no es de ninguna unidad (p. ej. la TC de un convenio) → a revisión, nunca solo.
 *  - Sin código: decide el EQUIPO (EquipmentMatcher). Equipo de una unidad → solo contra esa unidad;
 *    equipo capturado en dos unidades o desconocido (CD externos, otro centro) → a revisión.
 *  - Respaldo apagado por omisión: con `sedes.pacs_sin_codigo_hasta`, un equipo desconocido con fecha
 *    hasta ese día se liga contra la principal.
 *  - Ninguna unidad con códigos capturados → como antes: sin sede y sin restricción.
 */
final class PacsSite
{
    private function __construct(
        public readonly ?int $branchId,
        public readonly ?string $code,
        public readonly bool $autoLink,
        public readonly ?string $reason,
        public readonly ?int $equipmentId = null,
    ) {}

    public static function classify(DicomStudyData $d): self
    {
        $map = self::codeMap();
        $code = self::code($d->accessionNumber);
        if ($map === []) {
            return new self(null, $code, true, null);
        }

        if ($code !== null) {
            return isset($map[$code])
                ? new self($map[$code], $code, true, null)
                : new self(null, $code, false, "Código de sede «{$code}» sin unidad: revisar");
        }

        $equipment = app(EquipmentMatcher::class)->matches($d);
        $branches = $equipment->pluck('branch_id')->unique()->values();
        if ($branches->count() === 1) {
            return new self((int) $branches->first(), null, true, null, (int) $equipment->first()->id);
        }
        if ($branches->count() > 1) {
            return new self(null, null, false, 'Sin código de sede y el equipo está capturado en dos unidades: revisar');
        }

        $until = (string) config('sedes.pacs_sin_codigo_hasta', '');
        if ($until !== '' && $d->studyDate !== null && $d->studyDate <= $until) {
            return new self(Branch::where('is_main', true)->value('id'), null, true, null);
        }

        return new self(null, null, false, 'Sin código de sede y equipo desconocido ('.self::device($d).'): revisar');
    }

    /** «MR Philips Achieva · HOST-X» para la nota de la bandeja (sin datos del paciente). */
    private static function device(DicomStudyData $d): string
    {
        $parts = array_filter([implode('/', $d->modalities), $d->manufacturer, $d->model]);
        $station = $d->stationName ?: $d->sourceAet;

        return mb_substr(trim(implode(' ', $parts).($station ? ' · '.$station : '')) ?: 'sin datos del equipo', 0, 90);
    }

    /** «MDN-01234-5» → «MDN»; números solos, vacío o sin guion → null. */
    public static function code(?string $accession): ?string
    {
        return preg_match('/^\s*([A-Za-z]{2,8})-/', (string) $accession, $m) ? strtoupper($m[1]) : null;
    }

    /** @return array<string, int> código → unidad, de las unidades activas o no (los estudios viejos cuentan) */
    private static function codeMap(): array
    {
        $map = [];
        foreach (Branch::whereNotNull('pacs_codes')->get(['id', 'pacs_codes']) as $branch) {
            foreach (Branch::splitCodes($branch->pacs_codes) as $c) {
                $map[$c] = (int) $branch->id;
            }
        }

        return $map;
    }
}
