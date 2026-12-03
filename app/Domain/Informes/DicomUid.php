<?php

namespace App\Domain\Informes;

use Illuminate\Support\Str;

/** UID DICOM bajo la raíz 2.25 (UUID en decimal, ISO/IEC 9834-8): único sin registrar una raíz. */
class DicomUid
{
    public static function generate(): string
    {
        $hex = str_replace('-', '', (string) Str::uuid());
        // Hexadecimal de 128 bits a decimal sin extensiones (bcmath/gmp no son obligatorias).
        $dec = '0';
        foreach (str_split($hex) as $h) {
            $dec = self::mulAdd($dec, 16, hexdec($h));
        }

        return '2.25.'.ltrim($dec, '0');
    }

    private static function mulAdd(string $num, int $mul, int $add): string
    {
        $out = '';
        $carry = $add;
        for ($i = strlen($num) - 1; $i >= 0; $i--) {
            $v = ((int) $num[$i]) * $mul + $carry;
            $out = ($v % 10).$out;
            $carry = intdiv($v, 10);
        }
        while ($carry > 0) {
            $out = ($carry % 10).$out;
            $carry = intdiv($carry, 10);
        }

        return ltrim($out, '0') ?: '0';
    }
}
