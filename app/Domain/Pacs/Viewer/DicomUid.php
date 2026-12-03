<?php

declare(strict_types=1);

namespace App\Domain\Pacs\Viewer;

use Illuminate\Support\Str;

/** UID nuevo derivado de un UUID (DICOM PS3.5 B.2: raíz 2.25 y el UUID como entero decimal). */
final class DicomUid
{
    public static function make(): string
    {
        $hex = str_replace('-', '', (string) Str::uuid());
        $dec = '0';
        foreach (str_split($hex) as $digit) {
            $dec = self::mulAdd($dec, 16, hexdec($digit));
        }

        return '2.25.'.ltrim($dec, '0');
    }

    /** a * m + c sobre un entero decimal en texto (sin gmp ni bcmath, que no están en todos los servidores). */
    private static function mulAdd(string $a, int $m, int $c): string
    {
        $out = '';
        $carry = $c;
        for ($i = strlen($a) - 1; $i >= 0; $i--) {
            $v = ((int) $a[$i]) * $m + $carry;
            $out = ($v % 10).$out;
            $carry = intdiv($v, 10);
        }
        while ($carry > 0) {
            $out = ($carry % 10).$out;
            $carry = intdiv($carry, 10);
        }

        return $out;
    }
}
