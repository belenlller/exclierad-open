<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Código de barras CODE 128 en SVG, sin dependencias (para la tarjeta de cliente frecuente).
 *
 * Subconjunto C (pares de dígitos, el más compacto) cuando el texto es numérico de longitud par;
 * subconjunto B (ASCII 32–126) en otro caso. Dígito verificador módulo 103 y zona de silencio de
 * 10 módulos a cada lado, como pide la norma.
 */
final class Code128
{
    private const START_B = 104;

    private const START_C = 105;

    private const STOP = 106;

    private const QUIET_MODULES = 10;

    /**
     * Anchos barra/espacio de cada símbolo (valores 0–106). Cada símbolo suma 11 módulos (el de
     * paro, 13) y sus barras suman un número par: lo verifica Code128Test.
     */
    public const PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    /** @return list<int> valores de símbolo: arranque, datos, verificador y paro */
    public static function values(string $text): array
    {
        if ($text === '') {
            throw new InvalidArgumentException('No hay texto que codificar.');
        }

        if (preg_match('/^\d+$/', $text) && strlen($text) % 2 === 0) {
            $values = [self::START_C];
            foreach (str_split($text, 2) as $pair) {
                $values[] = (int) $pair;
            }
        } else {
            $values = [self::START_B];
            foreach (str_split($text) as $char) {
                $code = ord($char);
                if ($code < 32 || $code > 126) {
                    throw new InvalidArgumentException('Code 128 B solo admite ASCII imprimible.');
                }
                $values[] = $code - 32;
            }
        }

        $checksum = $values[0];
        foreach (array_slice($values, 1) as $i => $value) {
            $checksum += $value * ($i + 1);
        }
        $values[] = $checksum % 103;
        $values[] = self::STOP;

        return $values;
    }

    /** SVG escalable (ancho en módulos; el contenedor fija el tamaño). */
    public static function svg(string $text, int $height = 40): string
    {
        $x = self::QUIET_MODULES;
        $rects = '';
        foreach (self::values($text) as $value) {
            foreach (str_split(self::PATTERNS[$value]) as $i => $width) {
                $width = (int) $width;
                if ($i % 2 === 0) { // posiciones pares = barra; impares = espacio
                    $rects .= sprintf('<rect x="%d" y="0" width="%d" height="%d"/>', $x, $width, $height);
                }
                $x += $width;
            }
        }
        $total = $x + self::QUIET_MODULES;

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" preserveAspectRatio="xMidYMid meet" role="img" aria-label="%s" shape-rendering="crispEdges"><g fill="#000">%s</g></svg>',
            $total,
            $height,
            htmlspecialchars($text, ENT_QUOTES),
            $rects,
        );
    }
}
