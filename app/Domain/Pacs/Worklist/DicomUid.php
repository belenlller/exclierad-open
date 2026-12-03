<?php

namespace App\Domain\Pacs\Worklist;

use Illuminate\Support\Str;

/**
 * UID DICOM sin raíz registrada: la forma `2.25.<UUID en decimal>` de PS3.5 B.2, que no necesita
 * pedir una raíz de organización y no choca con otros sistemas.
 */
final class DicomUid
{
    public static function generate(): string
    {
        $hex = str_replace('-', '', (string) Str::uuid());

        return '2.25.'.gmp_strval(gmp_init($hex, 16), 10);
    }
}
