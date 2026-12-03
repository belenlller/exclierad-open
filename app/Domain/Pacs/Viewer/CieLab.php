<?php

declare(strict_types=1);

namespace App\Domain\Pacs\Viewer;

/**
 * Color de las anotaciones: sRGB (#rrggbb del visor) a CIELab con la codificación de DICOM (PS3.3 C.10.7.1.1:
 * L* de 0 a 100 y a*, b* de -128 a 127, escalados a 0-65535, iluminante D50 del espacio de conexión ICC) y de
 * regreso.
 */
final class CieLab
{
    // Matrices sRGB lineal a XYZ ya adaptadas a D50 (Bradford) y su inversa.
    private const RGB_TO_XYZ = [
        [0.4360747, 0.3850649, 0.1430804],
        [0.2225045, 0.7168786, 0.0606169],
        [0.0139322, 0.0971045, 0.7141733],
    ];

    private const XYZ_TO_RGB = [
        [3.1338561, -1.6168667, -0.4906146],
        [-0.9787684, 1.9161415, 0.0334540],
        [0.0719453, -0.2289914, 1.4052427],
    ];

    private const WHITE = [0.96422, 1.0, 0.82521];

    /** @return array{0:int,1:int,2:int} */
    public static function fromHex(string $hex): array
    {
        $hex = ltrim(trim($hex), '#');
        if (! preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
            $hex = 'ffff00';
        }
        $rgb = array_map(fn ($i) => hexdec(substr($hex, $i, 2)) / 255, [0, 2, 4]);
        $lin = array_map(fn ($c) => $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4, $rgb);
        $xyz = [];
        foreach (self::RGB_TO_XYZ as $row) {
            $xyz[] = $row[0] * $lin[0] + $row[1] * $lin[1] + $row[2] * $lin[2];
        }
        $f = fn ($t) => $t > 216 / 24389 ? $t ** (1 / 3) : (24389 / 27 * $t + 16) / 116;
        $fx = $f($xyz[0] / self::WHITE[0]);
        $fy = $f($xyz[1] / self::WHITE[1]);
        $fz = $f($xyz[2] / self::WHITE[2]);
        $l = 116 * $fy - 16;
        $a = 500 * ($fx - $fy);
        $b = 200 * ($fy - $fz);

        return [
            (int) round(max(0, min(100, $l)) * 65535 / 100),
            (int) round((max(-128, min(127, $a)) + 128) * 65535 / 255),
            (int) round((max(-128, min(127, $b)) + 128) * 65535 / 255),
        ];
    }

    /** @param  array<int, int|string>  $lab */
    public static function toHex(array $lab): string
    {
        if (count($lab) < 3) {
            return '#ffff00';
        }
        $l = (int) $lab[0] * 100 / 65535;
        $a = (int) $lab[1] * 255 / 65535 - 128;
        $b = (int) $lab[2] * 255 / 65535 - 128;
        $fy = ($l + 16) / 116;
        $fx = $fy + $a / 500;
        $fz = $fy - $b / 200;
        $inv = fn ($t) => $t ** 3 > 216 / 24389 ? $t ** 3 : (116 * $t - 16) / (24389 / 27);
        $xyz = [$inv($fx) * self::WHITE[0], ($l > 8 ? $fy ** 3 : $l / (24389 / 27)) * self::WHITE[1], $inv($fz) * self::WHITE[2]];
        $out = '#';
        foreach (self::XYZ_TO_RGB as $row) {
            $c = $row[0] * $xyz[0] + $row[1] * $xyz[1] + $row[2] * $xyz[2];
            $c = $c <= 0.0031308 ? 12.92 * $c : 1.055 * $c ** (1 / 2.4) - 0.055;
            $out .= str_pad(dechex((int) round(max(0, min(1, $c)) * 255)), 2, '0', STR_PAD_LEFT);
        }

        return $out;
    }
}
