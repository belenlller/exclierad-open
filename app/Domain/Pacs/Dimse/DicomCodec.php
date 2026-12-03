<?php

namespace App\Domain\Pacs\Dimse;

use RuntimeException;

/**
 * Codificación mínima de DICOM (PS3.5) para los servicios DIMSE propios: conjuntos de comando (siempre
 * Implicit VR Little Endian) y conjuntos de datos Implicit o Explicit VR Little Endian, con secuencias de
 * longitud definida o indefinida. No interpreta pixeles ni datos encapsulados: el MPPS no los lleva.
 *
 * Un conjunto de datos se representa como arreglo `['GGGGEEEE' => valor]`: el valor es la cadena cruda
 * del elemento o, si es secuencia, una lista de conjuntos de datos (sus ítems).
 */
final class DicomCodec
{
    public const IMPLICIT_LE = '1.2.840.10008.1.2';
    public const EXPLICIT_LE = '1.2.840.10008.1.2.1';

    /** VR con longitud de 4 bytes en Explicit VR (PS3.5 7.1.2). */
    private const LONG_VRS = ['OB', 'OD', 'OF', 'OL', 'OV', 'OW', 'SQ', 'UC', 'UN', 'UR', 'UT', 'SV', 'UV'];

    /** Secuencias que puede traer un MPPS, para reconocerlas en Implicit VR aunque vengan con longitud definida. */
    private const SEQUENCE_TAGS = [
        '00081032' => true, '00081110' => true, '00081120' => true, '00081140' => true, '00081199' => true,
        '00321064' => true, '00400008' => true, '00400100' => true, '00400220' => true, '00400260' => true,
        '00400270' => true, '00400281' => true, '00400340' => true, '0040A370' => true, '00080082' => true,
        '00081250' => true, '00400320' => true, '00400440' => true,
    ];

    /** VR de los elementos de comando que se codifican aquí (PS3.7 E.1). */
    private const COMMAND_VR = [
        0x0000 => 'UL', 0x0002 => 'UI', 0x0003 => 'UI', 0x0100 => 'US', 0x0110 => 'US', 0x0120 => 'US',
        0x0700 => 'US', 0x0800 => 'US', 0x0900 => 'US', 0x0902 => 'LO', 0x1000 => 'UI', 0x1001 => 'UI',
    ];

    private const UNDEFINED = 0xFFFFFFFF;

    /**
     * Conjunto de comando (grupo 0000) en Implicit VR Little Endian, con su CommandGroupLength.
     *
     * @param  array<int, string|int>  $elements  elemento del grupo 0000 => valor (int para US/UL)
     */
    public static function encodeCommand(array $elements): string
    {
        ksort($elements);
        $body = '';
        foreach ($elements as $element => $value) {
            if ($element === 0x0000) {
                continue;
            }
            $vr = self::COMMAND_VR[$element] ?? 'UI';
            $raw = match ($vr) {
                'US' => pack('v', (int) $value),
                'UL' => pack('V', (int) $value),
                'UI' => self::pad((string) $value, "\0"),
                default => self::pad((string) $value, ' '),
            };
            $body .= pack('vvV', 0x0000, $element, strlen($raw)).$raw;
        }

        return pack('vvV', 0x0000, 0x0000, 4).pack('V', strlen($body)).$body;
    }

    /** @return array<string, string|array> */
    public static function parseCommand(string $bytes): array
    {
        return self::parse($bytes, false);
    }

    /** Valor US (2 bytes) de un elemento crudo. */
    public static function us(array $ds, string $tag): ?int
    {
        $raw = $ds[$tag] ?? null;

        return is_string($raw) && strlen($raw) >= 2 ? unpack('v', $raw)[1] : null;
    }

    /** Valor de texto sin el relleno (espacios y nulos al final). */
    public static function str(array $ds, string $tag): ?string
    {
        $raw = $ds[$tag] ?? null;
        if (! is_string($raw)) {
            return null;
        }
        $v = rtrim($raw, " \0");

        return $v === '' ? null : ltrim($v, ' ');
    }

    /** Ítems de una secuencia (lista vacía si no está o no es secuencia). @return list<array> */
    public static function items(array $ds, string $tag): array
    {
        $v = $ds[$tag] ?? null;

        return is_array($v) ? array_values($v) : [];
    }

    /** @return array<string, string|array> */
    public static function parse(string $bytes, bool $explicit): array
    {
        $pos = 0;

        return self::parseElements($bytes, $pos, strlen($bytes), $explicit);
    }

    private static function parseElements(string $b, int &$pos, int $end, bool $explicit): array
    {
        $out = [];
        $end = min($end, strlen($b));
        while ($pos + 8 <= $end) {
            ['g' => $g, 'e' => $e] = unpack('vg/ve', $b, $pos);
            $tag = sprintf('%04X%04X', $g, $e);
            if ($g === 0xFFFE) {
                // Delimitador de ítem de longitud indefinida: cierra este nivel.
                $pos += 8;
                if ($tag === 'FFFEE00D') {
                    return $out;
                }

                continue;
            }
            $vr = null;
            if ($explicit) {
                $vr = substr($b, $pos + 4, 2);
                if (in_array($vr, self::LONG_VRS, true)) {
                    $len = unpack('V', $b, $pos + 8)[1];
                    $pos += 12;
                } else {
                    $len = unpack('v', $b, $pos + 6)[1];
                    $pos += 8;
                }
            } else {
                $len = unpack('V', $b, $pos + 4)[1];
                $pos += 8;
            }

            $isSequence = $vr === 'SQ'
                || ($vr === null || $vr === 'UN') && (isset(self::SEQUENCE_TAGS[$tag]) || $len === self::UNDEFINED
                    || ($len >= 8 && substr($b, $pos, 4) === "\xFE\xFF\x00\xE0"));
            if ($isSequence) {
                $out[$tag] = self::parseSequence($b, $pos, $len, $explicit && $vr !== 'UN');

                continue;
            }
            if ($len === self::UNDEFINED || $pos + $len > strlen($b)) {
                throw new RuntimeException("Elemento ($tag) con longitud inválida.");
            }
            $out[$tag] = substr($b, $pos, $len);
            $pos += $len;
        }

        return $out;
    }

    /** @return list<array> */
    private static function parseSequence(string $b, int &$pos, int $len, bool $explicit): array
    {
        $items = [];
        $end = $len === self::UNDEFINED ? strlen($b) : $pos + $len;
        while ($pos + 8 <= $end) {
            ['g' => $g, 'e' => $e, 'l' => $itemLen] = unpack('vg/ve/Vl', $b, $pos);
            $pos += 8;
            if ($g === 0xFFFE && $e === 0xE0DD) {
                break;
            }
            if ($g !== 0xFFFE || $e !== 0xE000) {
                throw new RuntimeException('Secuencia mal formada.');
            }
            if ($itemLen === self::UNDEFINED) {
                $items[] = self::parseElements($b, $pos, strlen($b), $explicit);
            } else {
                $itemEnd = $pos + $itemLen;
                $items[] = self::parseElements($b, $pos, $itemEnd, $explicit);
                $pos = $itemEnd;
            }
        }
        if ($len !== self::UNDEFINED) {
            $pos = $end;
        }

        return $items;
    }

    /**
     * Conjunto de datos en Implicit VR Little Endian (secuencias e ítems de longitud indefinida). Lo usan
     * las pruebas y la herramienta de ensayo para armar un MPPS como lo mandaría una modalidad.
     *
     * @param  array<string, string|array>  $ds  'GGGGEEEE' => cadena, o lista de ítems para una secuencia
     */
    public static function encodeImplicit(array $ds): string
    {
        ksort($ds);
        $out = '';
        foreach ($ds as $tag => $value) {
            $g = hexdec(substr($tag, 0, 4));
            $e = hexdec(substr($tag, 4, 4));
            if (is_array($value)) {
                $out .= pack('vvV', $g, $e, self::UNDEFINED);
                foreach ($value as $item) {
                    $out .= pack('vvV', 0xFFFE, 0xE000, self::UNDEFINED).self::encodeImplicit($item).pack('vvV', 0xFFFE, 0xE00D, 0);
                }
                $out .= pack('vvV', 0xFFFE, 0xE0DD, 0);

                continue;
            }
            // Los UID se rellenan con nulo; el resto, con espacio (PS3.5 6.2).
            $raw = self::pad((string) $value, self::looksLikeUid((string) $value) ? "\0" : ' ');
            $out .= pack('vvV', $g, $e, strlen($raw)).$raw;
        }

        return $out;
    }

    private static function looksLikeUid(string $v): bool
    {
        return (bool) preg_match('/^\d+(\.\d+){2,}$/', $v);
    }

    private static function pad(string $v, string $with): string
    {
        return strlen($v) % 2 === 1 ? $v.$with : $v;
    }
}
