<?php

declare(strict_types=1);

namespace App\Domain\Demo;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Foto base del demo público: el contenido de la base tal como quedó sembrada, para regresar a él (demo:restablecer).
 *
 * - Capturar: cada tabla (salvo las de EXCLUDED y las de `demo.restablecer.tablas_fuera`) se guarda en
 *   `<dir>/tablas/<tabla>.ndjson.gz`, un renglón JSON por fila, con el manifiesto (`manifest.json`): base, motor,
 *   fecha de la foto, filas por tabla, archivos que ya había en las carpetas de subidas e inventario del PACS.
 * - Restaurar: en una transacción, cada tabla de la foto se vacía y se vuelve a llenar con sus filas. Lo que agregaron
 *   los visitantes desaparece y lo sembrado que cambiaron o borraron regresa. Las fechas se corren por semanas
 *   completas desde la foto (ver shiftWeeks): la siembra es relativa a «hoy» (agenda y lista de trabajo de esta
 *   semana) y así el demo no se queda en la semana en que se capturó; el día de la semana no cambia.
 *
 * No toca las cuentas (`users`), las sesiones, la caché ni la cola, ni ninguna tabla que no esté en la foto.
 */
final class DemoSnapshot
{
    /** Tablas que nunca entran a la foto ni se restauran: cuentas, sesiones, caché, cola y bitácoras del motor. */
    public const EXCLUDED = [
        'migrations', 'users', 'password_reset_tokens', 'password_resets', 'sessions', 'cache', 'cache_locks',
        'jobs', 'job_batches', 'failed_jobs', 'personal_access_tokens', 'sqlite_sequence',
        'telescope_entries', 'telescope_entries_tags', 'telescope_monitoring', 'pulse_entries', 'pulse_aggregates',
        'pulse_values',
    ];

    /** Columnas de fecha que no se corren: nacimiento (la edad avanza sola) y fechas dentro de un payload sellado. */
    private const NO_SHIFT_COLUMN = '/(birth|nacimiento|^dob$|fecha_nac)/i';

    private const NO_SHIFT = ['radpath_correlations.follow_up_due_on'];

    private const CHUNK = 500;

    public function __construct(private readonly string $dir) {}

    public static function fromConfig(): self
    {
        return new self(rtrim((string) config('demo.restablecer.dir'), '/'));
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public function exists(): bool
    {
        return is_file($this->dir.'/manifest.json');
    }

    /** @return array<string, mixed> */
    public function manifest(): array
    {
        if (! $this->exists()) {
            throw new RuntimeException('No hay foto base del demo: corre `php artisan demo:restablecer --capturar` después de sembrar.');
        }
        $m = json_decode((string) file_get_contents($this->dir.'/manifest.json'), true);
        if (! is_array($m) || ! is_array($m['tables'] ?? null)) {
            throw new RuntimeException('La foto base del demo está dañada (manifest.json).');
        }

        return $m;
    }

    /**
     * Tablas de la base conectada que entran a la foto. Solo las de su propio esquema: en MySQL y MariaDB,
     * `getTables()` sin esquema lista las tablas de todas las bases del servidor (en un servidor compartido, las de los demás
     * sistemas); se encontró al probar contra la MariaDB local.
     *
     * @return list<string>
     */
    public static function tables(Connection $db): array
    {
        $skip = array_merge(self::EXCLUDED, (array) config('demo.restablecer.tablas_fuera', []));
        $builder = Schema::connection($db->getName());
        $schema = $builder->getCurrentSchemaName();
        $rows = array_filter($builder->getTables($builder->getCurrentSchemaListing()),
            fn ($t) => $schema === null || ! isset($t['schema']) || $t['schema'] === $schema);
        $names = array_map(fn ($t) => (string) ($t['name'] ?? $t), $rows);

        return array_values(array_filter($names, fn ($t) => ! in_array($t, $skip, true) && ! str_starts_with($t, 'sqlite_')));
    }

    /**
     * Guarda la foto. La carpeta anterior se conserva como `<dir>.anterior` hasta que la nueva queda completa.
     *
     * @param  array<string, mixed>  $extra  datos que se suman al manifiesto (archivos, PACS)
     * @return array<string, int> filas por tabla
     */
    public function capture(Connection $db, array $extra): array
    {
        $tmp = $this->dir.'.nueva';
        File::deleteDirectory($tmp);
        File::ensureDirectoryExists($tmp.'/tablas', 0700);
        $counts = [];
        $structure = [];
        foreach (self::tables($db) as $table) {
            $out = gzopen("{$tmp}/tablas/{$table}.ndjson.gz", 'wb6');
            $n = 0;
            $query = $db->table($table);
            $pk = $this->primaryKey($db, $table);
            foreach (($pk !== null ? $query->orderBy($pk) : $query)->cursor() as $row) {
                gzwrite($out, json_encode(self::encodeRow((array) $row), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n");
                $n++;
            }
            gzclose($out);
            $counts[$table] = $n;
            $structure[$table] = ['columns' => $this->columnTypes($db, $table), 'parents' => self::parentsOf($db, $table)];
        }
        $manifest = $extra + [
            'version' => 1,
            'captured_at' => now()->toIso8601String(),
            'driver' => $db->getDriverName(),
            'database' => DemoReset::databaseName($db),
            'tables' => $counts,
            // Estructura de cada tabla, para no volver a preguntarla a information_schema al limpiar (en MariaDB son
            // decenas de segundos); se usa mientras no haya migraciones nuevas.
            'structure' => $structure,
            'migrations' => $db->table('migrations')->count(),
        ];
        file_put_contents("{$tmp}/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        @chmod("{$tmp}/manifest.json", 0600);

        $old = $this->dir.'.anterior';
        File::deleteDirectory($old);
        if (is_dir($this->dir)) {
            rename($this->dir, $old);
        }
        rename($tmp, $this->dir);

        return $counts;
    }

    /**
     * Regresa la base a la foto, en una transacción. Devuelve [tabla => [antes, después]] y las semanas corridas.
     *
     * @return array{tables: array<string, array{0: int, 1: int}>, weeks: int, skipped: list<string>}
     */
    /**
     * @param  array{weeks?: int, checksums?: array<string, string>}  $previous  lo que dejó la limpieza anterior (MySQL):
     *                                                                            una tabla que no cambió desde entonces
     *                                                                            y con el mismo corrimiento no se toca
     * @return array{tables: array<string, array{0: int, 1: int}>, weeks: int, skipped: list<string>, unchanged: int, checksums: array<string, string>}
     */
    public function restore(Connection $db, ?CarbonImmutable $now = null, array $previous = []): array
    {
        $m = $this->manifest();
        $now ??= CarbonImmutable::now();
        $weeks = self::shiftWeeks(CarbonImmutable::parse((string) $m['captured_at']), $now);
        $current = self::tables($db);
        $tables = array_values(array_filter(array_keys($m['tables']), fn ($t) => in_array($t, $current, true)));
        $skipped = array_values(array_diff($current, $tables)); // tablas nuevas desde la foto: no se tocan
        // MySQL y MariaDB: lo que no cambió desde la limpieza anterior (misma suma de CHECKSUM TABLE y mismo
        // corrimiento) no se vacía ni se vuelve a llenar, y tampoco se consulta su estructura (en MariaDB cada consulta
        // a information_schema tarda). Así la transacción detiene poco tiempo las escrituras de los visitantes.
        $same = [];
        if (($previous['weeks'] ?? null) === $weeks) {
            foreach ($tables as $t) {
                $sum = self::checksum($db, $t);
                if ($sum !== null && ($previous['checksums'][$t] ?? null) === $sum) {
                    $same[$t] = $sum;
                }
            }
        }
        $known = is_array($m['structure'] ?? null) && (int) ($m['migrations'] ?? -1) === (int) $db->table('migrations')->count()
            ? $m['structure'] : null;
        $ordered = $this->dependencyOrder($db, array_values(array_filter($tables, fn ($t) => ! isset($same[$t]))),
            $known === null ? null : array_map(fn ($s) => (array) ($s['parents'] ?? []), $known));
        $columns = [];
        foreach ($ordered as $t) {
            $columns[$t] = isset($known[$t]['columns']) ? (array) $known[$t]['columns'] : $this->columnTypes($db, $t);
        }

        $report = [];
        $run = function () use ($db, $ordered, $columns, $weeks, &$report) {
            foreach (array_reverse($ordered) as $t) {
                $report[$t] = [(int) $db->table($t)->count(), 0];
                $db->table($t)->delete();
            }
            foreach ($ordered as $t) {
                $report[$t][1] = $this->load($db, $t, $columns[$t], $weeks);
            }
        };
        if ($ordered !== []) {
            Schema::connection($db->getName())->withoutForeignKeyConstraints(fn () => $db->transaction($run));
        }

        $checksums = $same;
        foreach ($ordered as $t) {
            if (($sum = self::checksum($db, $t)) !== null) {
                $checksums[$t] = $sum;
            }
        }

        return ['tables' => $report, 'weeks' => $weeks, 'skipped' => $skipped, 'unchanged' => count($same), 'checksums' => $checksums];
    }

    /** Suma de la tabla en MySQL o MariaDB (CHECKSUM TABLE); null en otros motores. */
    private static function checksum(Connection $db, string $table): ?string
    {
        if (! in_array($db->getDriverName(), ['mysql', 'mariadb'], true) || preg_match('/^[A-Za-z0-9_]+$/', $table) !== 1) {
            return null;
        }
        $row = (array) ($db->selectOne('CHECKSUM TABLE `'.$table.'`') ?? []);
        $sum = $row['Checksum'] ?? null;

        return $sum === null ? null : (string) $sum;
    }

    /** Semanas completas entre la foto y ahora (0 si la foto es de esta semana o del futuro). */
    public static function shiftWeeks(CarbonImmutable $capturedAt, CarbonImmutable $now): int
    {
        return max(0, intdiv((int) floor($capturedAt->diffInDays($now, false)), 7));
    }

    /** @param array<string, string> $types columna => tipo */
    private function load(Connection $db, string $table, array $types, int $weeks): int
    {
        $file = "{$this->dir}/tablas/{$table}.ndjson.gz";
        if (! is_file($file)) {
            throw new RuntimeException("Falta la tabla {$table} en la foto base.");
        }
        $shift = [];
        foreach ($types as $col => $type) {
            if ($weeks > 0 && preg_match('/^(date|datetime|timestamp)/i', $type) === 1
                && preg_match(self::NO_SHIFT_COLUMN, $col) !== 1 && ! in_array("{$table}.{$col}", self::NO_SHIFT, true)) {
                $shift[$col] = true;
            }
        }
        $in = gzopen($file, 'rb');
        $batch = [];
        $n = 0;
        try {
            while (($line = gzgets($in)) !== false) {
                if (trim($line) === '') {
                    continue;
                }
                $row = self::decodeRow((array) json_decode($line, true, 512, JSON_THROW_ON_ERROR));
                // Solo columnas que siguen existiendo (una migración pudo quitar alguna).
                $row = array_intersect_key($row, $types);
                foreach ($shift as $col => $_) {
                    if (is_string($row[$col] ?? null)) {
                        $row[$col] = self::shiftValue($row[$col], $weeks);
                    }
                }
                $batch[] = $row;
                if (count($batch) >= self::CHUNK) {
                    $db->table($table)->insert($batch);
                    $n += count($batch);
                    $batch = [];
                }
            }
            if ($batch !== []) {
                $db->table($table)->insert($batch);
                $n += count($batch);
            }
        } finally {
            gzclose($in);
        }

        return $n;
    }

    /** Corre una fecha («Y-m-d» o «Y-m-d H:i:s[.u]») $weeks semanas; lo que no tenga esa forma se deja igual. */
    public static function shiftValue(string $value, int $weeks): string
    {
        if ($weeks === 0 || preg_match('/^(\d{4}-\d{2}-\d{2})((?:[ T]\d{2}:\d{2}:\d{2})(?:\.\d+)?)?(.*)$/', $value, $m) !== 1) {
            return $value;
        }
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $m[1], 'UTC');
        if ($date === false) {
            return $value;
        }

        return $date->addWeeks($weeks)->format('Y-m-d').($m[2] ?? '').($m[3] ?? '');
    }

    /** @return array<string, string> columna => tipo */
    private function columnTypes(Connection $db, string $table): array
    {
        $out = [];
        foreach (Schema::connection($db->getName())->getColumns($table) as $c) {
            $out[(string) $c['name']] = strtolower((string) ($c['type_name'] ?? $c['type'] ?? ''));
        }

        return $out;
    }

    private function primaryKey(Connection $db, string $table): ?string
    {
        foreach (Schema::connection($db->getName())->getIndexes($table) as $idx) {
            if (($idx['primary'] ?? false) && count($idx['columns'] ?? []) === 1) {
                return (string) $idx['columns'][0];
            }
        }

        return null;
    }

    /**
     * Padres antes que hijos (llaves foráneas), para vaciar al revés y llenar al derecho aun donde el motor no deja
     * apagar las llaves dentro de una transacción (SQLite).
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    private function dependencyOrder(Connection $db, array $tables, ?array $known = null): array
    {
        $deps = [];
        foreach ($tables as $t) {
            $deps[$t] = [];
            foreach ($known[$t] ?? self::parentsOf($db, $t) as $parent) {
                if ($parent !== $t && in_array($parent, $tables, true)) {
                    $deps[$t][] = $parent;
                }
            }
        }
        $out = [];
        $state = [];
        $visit = function (string $t) use (&$visit, &$out, &$state, $deps) {
            if (($state[$t] ?? 0) === 2 || ($state[$t] ?? 0) === 1) {
                return; // ya está, o es un ciclo: se rompe aquí
            }
            $state[$t] = 1;
            foreach ($deps[$t] as $p) {
                $visit($p);
            }
            $state[$t] = 2;
            $out[] = $t;
        };
        foreach ($tables as $t) {
            $visit($t);
        }

        return $out;
    }

    /** @return list<string> tablas a las que apunta alguna llave foránea de esta */
    private static function parentsOf(Connection $db, string $table): array
    {
        return array_values(array_unique(array_map(fn ($fk) => (string) ($fk['foreign_table'] ?? ''),
            Schema::connection($db->getName())->getForeignKeys($table))));
    }

    /** Lo que no es UTF-8 válido (binario) viaja en base64. */
    private static function encodeRow(array $row): array
    {
        foreach ($row as $k => $v) {
            if (is_string($v) && ! mb_check_encoding($v, 'UTF-8')) {
                $row[$k] = ['__b64' => base64_encode($v)];
            }
        }

        return $row;
    }

    private static function decodeRow(array $row): array
    {
        foreach ($row as $k => $v) {
            if (is_array($v) && isset($v['__b64'])) {
                $row[$k] = (string) base64_decode((string) $v['__b64'], true);
            }
        }

        return $row;
    }
}
