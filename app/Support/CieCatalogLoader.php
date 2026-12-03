<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Carga de un catálogo oficial de diagnósticos (CIE-10 o CIE-11) en `medical_catalogs` desde un CSV de
 * dos columnas: código y descripción. La usan `catalogos:cargar-cie` y MedicalCatalogsSeeder.
 *
 * Ninguno de los dos viene en el repositorio: cada instalación obtiene el CIE-10 de la fuente oficial de su
 * autoridad sanitaria o de la OMS/OPS y el CIE-11 de la OMS, según su licencia, y los carga con el comando (o
 * deja el CIE-11 en database/data/cie11.csv para la siembra). Nunca toca los diagnósticos PERSONAL de los
 * médicos (los oficiales no tienen `user_id`).
 */
final class CieCatalogLoader
{
    public const TYPES = ['CIE10', 'CIE11'];

    /** Encabezados que se reconocen en el primer renglón y se saltan. */
    private const HEADERS = ['codigo', 'código', 'code', 'clave'];

    private const MAX_CODE = 50;

    /** «CIE-10», «cie10» o «CIE 10» → «CIE10»; null si no es un tipo oficial. */
    public static function normalizeType(string $type): ?string
    {
        $normal = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $type));

        return in_array($normal, self::TYPES, true) ? $normal : null;
    }

    /**
     * Lee el CSV. Salta el encabezado, los renglones vacíos o incompletos y los códigos de más de 50
     * caracteres. Un código repetido se queda con la última descripción. Texto que no es UTF-8 se lee
     * como Windows-1252 (la forma en que suelen venir las hojas exportadas desde Excel).
     *
     * @return array{rows: array<string, string>, skipped: int}
     */
    public static function read(string $path): array
    {
        $fh = @fopen($path, 'r');
        if ($fh === false) {
            throw new RuntimeException("No se puede leer {$path}.");
        }
        $rows = [];
        $skipped = 0;
        $first = true;
        try {
            while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
                $code = self::utf8(trim((string) ($row[0] ?? '')));
                $description = self::utf8(trim((string) ($row[1] ?? '')));
                if ($first) {
                    $first = false;
                    $code = (string) preg_replace('/^\x{FEFF}/u', '', $code);
                    if (in_array(mb_strtolower($code), self::HEADERS, true)) {
                        continue;
                    }
                }
                if ($code === '' || $description === '' || mb_strlen($code) > self::MAX_CODE) {
                    $skipped++;

                    continue;
                }
                $rows[$code] = $description;
            }
        } finally {
            fclose($fh);
        }

        return ['rows' => $rows, 'skipped' => $skipped];
    }

    /**
     * Inserta los códigos nuevos y actualiza la descripción de los que cambiaron. Con $replace, primero
     * borra los oficiales de ese tipo (no los PERSONAL). Todo en una transacción.
     *
     * @param  array<string, string>  $rows  código => descripción
     * @return array{nuevos: int, actualizados: int, sin_cambio: int, borrados: int}
     */
    public static function load(string $type, array $rows, bool $replace = false): array
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new RuntimeException("Tipo de catálogo no válido: {$type}.");
        }

        return DB::transaction(function () use ($type, $rows, $replace) {
            $official = fn () => DB::table('medical_catalogs')->where('type', $type)->whereNull('user_id');
            $deleted = $replace ? $official()->delete() : 0;
            $existing = $official()->pluck('description', 'code')->all();
            $stats = ['nuevos' => 0, 'actualizados' => 0, 'sin_cambio' => 0, 'borrados' => $deleted];
            $now = now();
            $batch = [];

            foreach ($rows as $code => $description) {
                $code = (string) $code;
                if (! array_key_exists($code, $existing)) {
                    $batch[] = ['code' => $code, 'description' => $description, 'type' => $type,
                        'user_id' => null, 'created_at' => $now, 'updated_at' => $now];
                    $stats['nuevos']++;
                    if (count($batch) >= 1000) {
                        DB::table('medical_catalogs')->insert($batch);
                        $batch = [];
                    }
                } elseif ($existing[$code] !== $description) {
                    $official()->where('code', $code)->update(['description' => $description, 'updated_at' => $now]);
                    $stats['actualizados']++;
                } else {
                    $stats['sin_cambio']++;
                }
            }
            if ($batch !== []) {
                DB::table('medical_catalogs')->insert($batch);
            }

            return $stats;
        });
    }

    private static function utf8(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
}
