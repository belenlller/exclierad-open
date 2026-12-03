<?php

namespace App\Domain\Pacs\Worklist;

use App\Models\Study;

/**
 * AccessionNumber propio: prefijo de la instancia más el folio del estudio con ocho dígitos (SH, máximo
 * 16 caracteres). Es determinista, así que de un AccessionNumber que regresa en un DICOM o en un MPPS
 * se recupera el folio sin consultar otra tabla.
 */
final class AccessionNumber
{
    public static function for(Study|int $study): string
    {
        $id = $study instanceof Study ? (int) $study->id : $study;

        return self::prefix().str_pad((string) $id, 8, '0', STR_PAD_LEFT);
    }

    /** Folio del estudio para un AccessionNumber de este sistema, o null si no es nuestro. */
    public static function studyId(?string $accession): ?int
    {
        $accession = strtoupper(trim((string) $accession));
        $prefix = self::prefix();
        if ($accession === '' || ($prefix !== '' && ! str_starts_with($accession, $prefix))) {
            return null;
        }
        $digits = substr($accession, strlen($prefix));

        return $digits !== '' && ctype_digit($digits) ? (int) $digits : null;
    }

    private static function prefix(): string
    {
        return strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string) config('dicom.mwl.accession_prefix', 'A')), 0, 4));
    }
}
