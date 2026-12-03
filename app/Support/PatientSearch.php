<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Pdo\Sqlite;

/**
 * Búsqueda de pacientes por nombre (BM-01).
 *
 * - Cada palabra del texto se busca por separado y TODAS deben aparecer en alguna columna: «PRUEBA BETA»,
 *   «BETA PRUEBA» y «beta prueba» encuentran al mismo paciente, en cualquier orden.
 * - Sin importar acentos ni mayúsculas: «garcia» encuentra «García» y al revés.
 *   - MySQL/MariaDB: el texto buscado lleva COLLATE utf8mb4_unicode_ci (insensible a acentos y mayúsculas),
 *     sin depender de la intercalación con que se haya creado la tabla.
 *   - SQLite (pruebas y entornos locales): función `sin_acentos()` registrada en la conexión.
 * - Los comodines de LIKE (% y _) que escriba el usuario se escapan.
 */
final class PatientSearch
{
    /** Columnas de nombre del expediente. */
    public const NAME_COLUMNS = ['first_name', 'paternal_last_name', 'maternal_last_name'];

    /** Columnas de nombre más datos de contacto e identidad (buscador general de pacientes). */
    public const ALL_COLUMNS = ['first_name', 'paternal_last_name', 'maternal_last_name', 'curp', 'email',
        'phone_primary', 'phone_secondary'];

    /** Palabras del texto de búsqueda, sin acentos y en minúsculas. */
    public static function words(?string $term): array
    {
        $term = self::fold((string) $term);
        $words = preg_split('/[\s,]+/u', $term, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique($words));
    }

    /** Minúsculas y sin acentos ni diéresis (ñ → n). */
    public static function fold(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');

        return strtr($text, [
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'ã' => 'a',
            'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
            'ñ' => 'n', 'ç' => 'c',
        ]);
    }

    /**
     * Agrega al query (de la tabla patients) la condición: cada palabra aparece en alguna de las columnas.
     * Sin palabras no filtra nada.
     *
     * @param  Builder|QueryBuilder  $query
     */
    public static function apply($query, ?string $term, array $columns = self::NAME_COLUMNS, ?string $table = null): void
    {
        $words = self::words($term);
        if ($words === []) {
            return;
        }

        $connection = $query->getConnection();
        $driver = $connection->getDriverName();
        if ($driver === 'sqlite') {
            self::registerSqliteFunction($connection->getPdo());
        }
        $grammar = $query instanceof Builder ? $query->getQuery()->getGrammar() : $query->getGrammar();

        foreach ($words as $word) {
            $like = '%'.addcslashes($word, '%_\\').'%';
            $query->where(function ($w) use ($columns, $like, $driver, $grammar, $table) {
                foreach ($columns as $column) {
                    $col = $grammar->wrap($table ? "{$table}.{$column}" : $column);
                    if ($driver === 'mysql' || $driver === 'mariadb') {
                        $w->orWhereRaw("{$col} LIKE ? COLLATE utf8mb4_unicode_ci ESCAPE '\\\\'", [$like]);
                    } elseif ($driver === 'sqlite') {
                        $w->orWhereRaw("sin_acentos({$col}) LIKE ? ESCAPE '\\'", [$like]);
                    } else {
                        $w->orWhereRaw("LOWER({$col}) LIKE ? ESCAPE '\\'", [$like]);
                    }
                }
            });
        }
    }

    private static function registerSqliteFunction(\PDO $pdo): void
    {
        $fn = fn ($value) => $value === null ? null : self::fold((string) $value);
        if ($pdo instanceof Sqlite) {
            $pdo->createFunction('sin_acentos', $fn, 1, Sqlite::DETERMINISTIC);
        } else {
            $pdo->sqliteCreateFunction('sin_acentos', $fn, 1, \PDO::SQLITE_DETERMINISTIC);
        }
    }
}
