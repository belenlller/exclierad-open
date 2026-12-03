<?php

namespace App\Domain\Media;

/**
 * UIDs DICOM propios. Por omisión, la forma «2.25.<UUID en decimal>» (PS3.5 B.2), que no necesita raíz
 * registrada; con `medios.uid_root` se usa la raíz de la institución más un número aleatorio.
 */
final class DicomUid
{
    public static function generate(): string
    {
        $root = trim((string) config('medios.uid_root'), '. ');
        if ($root !== '' && preg_match('/^[0-9]+(\.[0-9]+)*$/', $root)) {
            $uid = $root.'.'.time().'.'.random_int(1, PHP_INT_MAX);

            return substr($uid, 0, 64);
        }

        return '2.25.'.self::hexToDec(bin2hex(random_bytes(16)));
    }

    public static function valid(?string $uid): bool
    {
        return is_string($uid) && strlen($uid) <= 64 && preg_match('/^(0|[1-9][0-9]*)(\.(0|[1-9][0-9]*))+$/', $uid) === 1;
    }

    /** Hexadecimal de 128 bits a decimal sin extensiones (bcmath/gmp pueden no estar). */
    private static function hexToDec(string $hex): string
    {
        $dec = '0';
        foreach (str_split($hex) as $h) {
            $carry = hexdec($h);
            $out = '';
            for ($i = strlen($dec) - 1; $i >= 0; $i--) {
                $v = ((int) $dec[$i]) * 16 + $carry;
                $out = ($v % 10).$out;
                $carry = intdiv($v, 10);
            }
            while ($carry > 0) {
                $out = ($carry % 10).$out;
                $carry = intdiv($carry, 10);
            }
            $dec = ltrim($out, '0') ?: '0';
        }

        return $dec;
    }
}
