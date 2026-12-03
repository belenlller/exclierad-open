<?php

namespace App\Domain\Pacs;

use App\Models\Patient;

/**
 * Compara el nombre DICOM (`PATERNO MATERNO^NOMBRES`, tecleado en la modalidad) con el del expediente.
 * Sin acentos, sin `^`, sin importar el orden y tolerando un error de dedo en palabras largas. Es la misma
 * regla que el puente de CR (al menos dos palabras en común), con un candado: si una de las dos versiones
 * es corta, tienen que coincidir todas sus palabras.
 */
class NameMatcher
{
    /** Partículas que no identifican a nadie. */
    private const STOP = ['DE', 'DEL', 'LA', 'LAS', 'LOS', 'Y', 'VDA', 'VIUDA', 'SR', 'SRA', 'SRITA', 'RN'];

    /** @return list<string> palabras normalizadas, sin repetir */
    public static function tokens(?string $name): array
    {
        $name = self::repairMojibake((string) $name);
        // Sin acentos por descomposición (Ñ → N): iconv//TRANSLIT de macOS deja apóstrofos («JOS'E»).
        $plain = preg_replace('/\p{Mn}+/u', '', \Normalizer::normalize($name, \Normalizer::FORM_D) ?: $name) ?? $name;
        $parts = preg_split('/[^A-Z0-9]+/', mb_strtoupper($plain, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter(
            $parts,
            fn (string $t) => strlen($t) >= 2 && ! in_array($t, self::STOP, true),
        )));
    }

    /** @return list<string> */
    public static function patientTokens(Patient $patient): array
    {
        return self::tokens(implode(' ', [$patient->first_name, $patient->paternal_last_name, $patient->maternal_last_name]));
    }

    /** Palabras en común (una palabra cuenta una sola vez). */
    public static function common(array $a, array $b): int
    {
        $pool = $b;
        $hits = 0;
        foreach ($a as $token) {
            foreach ($pool as $i => $other) {
                if (self::sameToken($token, $other)) {
                    $hits++;
                    unset($pool[$i]);
                    break;
                }
            }
        }

        return $hits;
    }

    /** ¿Es la misma persona por el nombre? */
    public static function agrees(array $a, array $b): bool
    {
        if ($a === [] || $b === []) {
            return false;
        }
        $common = self::common($a, $b);

        return $common >= 2 && ($common >= min(count($a), count($b)) || $common >= 3);
    }

    private static function sameToken(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }

        // Un error de dedo (GONZALEZ/GONZALES) solo en palabras largas: en las cortas cambia el nombre.
        return strlen($a) >= 5 && strlen($b) >= 5 && levenshtein($a, $b) <= 1;
    }

    /** «PEÃ‘A» (UTF-8 leído como Windows-1252 en la modalidad) → «PEÑA». */
    private static function repairMojibake(string $s): string
    {
        if (! preg_match('/[ÃÂ]/u', $s)) {
            return $s;
        }
        $fixed = @mb_convert_encoding($s, 'Windows-1252', 'UTF-8');

        return is_string($fixed) && mb_check_encoding($fixed, 'UTF-8') ? $fixed : $s;
    }
}
