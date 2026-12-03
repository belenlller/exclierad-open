<?php

declare(strict_types=1);

namespace App\Domain\Demo;

use App\Console\Commands\ColaboracionDepurar;
use App\Models\User;
use App\Support\DemoAccess;
use App\Support\PublicDemo;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Limpieza periódica del demo público (demo:restablecer): regresa la base a la foto base, borra los archivos que
 * subieron los visitantes, vacía cachés y cuotas, cierra la colaboración y retira del PACS del demo lo que no es de
 * la colección sembrada. No toca las cuentas.
 *
 * Guardas duras, antes de cambiar nada (guards()): DEMO_PUBLICO encendido; `clinic_live` apagado; la base es la que
 * nombra DEMO_RESTABLECER_BASE (vacía = nunca corre) y la misma de la foto; no hay cuentas nuevas que no sean demo
 * ni administradores reales del demo; el PACS (si está configurado) es el del demo.
 *
 * El estado (última limpieza) vive en un archivo junto a la foto, fuera de la base: la restauración no lo pisa.
 */
final class DemoReset
{
    /** Carpetas temporales: se vacía lo que tenga más de este tiempo (una petición en curso no pierde su archivo). */
    private const TMP_GRACE_SECONDS = 900;

    public static function enabled(): bool
    {
        return PublicDemo::enabled() && trim((string) config('demo.restablecer.base', '')) !== '';
    }

    public static function intervalHours(): int
    {
        return max(0, (int) config('demo.restablecer.horas', 24));
    }

    /** Nombre de la base de la conexión (archivo, sin carpeta, en SQLite). */
    public static function databaseName(Connection $db): string
    {
        $name = (string) $db->getDatabaseName();

        return $db->getDriverName() === 'sqlite' && $name !== ':memory:' ? basename($name) : $name;
    }

    /**
     * Por qué no se puede correr (capturar o restaurar) contra esta base, o [] si se puede.
     *
     * @return list<string>
     */
    public static function guards(Connection $db, bool $restoring): array
    {
        $why = [];
        if (! PublicDemo::enabled()) {
            $why[] = 'DEMO_PUBLICO no está encendido: esta instalación no es el demo público.';
        }
        try {
            if (DemoAccess::clinicLive()) {
                $why[] = 'La base está declarada en vivo (clinic_live): tiene o tendrá datos reales.';
            }
        } catch (\Throwable) {
            $why[] = 'No se pudo leer clinic_live.';
        }
        $expected = trim((string) config('demo.restablecer.base', ''));
        $actual = self::databaseName($db);
        if ($expected === '') {
            $why[] = 'DEMO_RESTABLECER_BASE está vacía: nombra ahí la base del demo para permitir la limpieza.';
        } elseif ($expected !== $actual) {
            $why[] = "La base conectada ({$actual}) no es la del demo ({$expected}).";
        }
        if ($restoring) {
            $snap = DemoSnapshot::fromConfig();
            if (! $snap->exists()) {
                $why[] = 'No hay foto base: corre `php artisan demo:restablecer --capturar` justo después de sembrar.';
            } else {
                $m = $snap->manifest();
                if (($m['database'] ?? null) !== $actual || ($m['driver'] ?? null) !== $db->getDriverName()) {
                    $why[] = 'La foto base es de otra base ('.($m['database'] ?? '?').').';
                }
                $known = array_map('intval', (array) ($m['users'] ?? []));
                $strangers = User::query()->where(fn ($q) => $q->where('is_demo', false)->orWhereNull('is_demo'))
                    ->whereNotIn('id', $known ?: [0])->get()->reject(fn (User $u) => PublicDemo::isRealAdmin($u));
                if ($strangers->isNotEmpty()) {
                    $why[] = 'Hay '.$strangers->count().' cuenta(s) que no son del demo ni de DEMO_PUBLICO_ADMINS: puede haber uso real.';
                }
            }
        }
        if (DemoPacsCleaner::configured() && ($p = DemoPacsCleaner::credentialProblem()) !== null) {
            $why[] = $p;
        }

        return $why;
    }

    // ── Estado y próxima limpieza ─────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public static function state(): array
    {
        $file = self::stateFile();
        $s = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

        return is_array($s) ? $s : [];
    }

    /** Cuándo toca la siguiente limpieza según la última (null si no hay foto o el intervalo es 0); puede estar en el pasado. */
    public static function scheduledAt(): ?CarbonImmutable
    {
        $hours = self::intervalHours();
        if ($hours === 0) {
            return null;
        }
        $last = self::state()['last_reset_at'] ?? null;
        if (! is_string($last)) {
            $snap = DemoSnapshot::fromConfig();
            try {
                $last = $snap->exists() ? ($snap->manifest()['captured_at'] ?? null) : null;
            } catch (\Throwable) {
                $last = null;
            }
        }

        return is_string($last) ? CarbonImmutable::parse($last)->addHours($hours) : null;
    }

    /** Para el aviso: la próxima limpieza; si ya tocaba, la siguiente pasada del programador (cada 10 minutos). */
    public static function nextAt(): ?CarbonImmutable
    {
        $at = self::scheduledAt();
        if ($at === null || $at->isFuture()) {
            return $at;
        }
        $now = CarbonImmutable::now();

        return $now->addMinutes(10 - $now->minute % 10)->startOfMinute();
    }

    public static function due(): bool
    {
        $at = self::scheduledAt();

        return $at !== null && ! $at->isFuture();
    }

    private static function stateFile(): string
    {
        return rtrim((string) config('demo.restablecer.dir'), '/').'.estado.json';
    }

    private static function saveState(array $state): void
    {
        $file = self::stateFile();
        File::ensureDirectoryExists(dirname($file));
        file_put_contents($file, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        @chmod($file, 0600);
    }

    // ── Capturar y restaurar ─────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> resumen */
    public static function capture(Connection $db): array
    {
        if (($why = self::guards($db, false)) !== []) {
            throw new RuntimeException(implode(' ', $why));
        }
        $pacs = null;
        if (DemoPacsCleaner::configured()) {
            $pacs = (new DemoPacsCleaner)->protectedFromCurrent();
        }
        // Foto nueva: las sumas de la limpieza anterior ya no sirven para saltar tablas.
        $state = self::state();
        unset($state['checksums'], $state['weeks']);
        self::saveState($state);
        $counts = DemoSnapshot::fromConfig()->capture($db, [
            'users' => User::query()->pluck('id')->all(),
            'files' => self::fileInventory(),
            'pacs' => $pacs,
        ]);

        return ['tables' => count($counts), 'rows' => array_sum($counts), 'files' => count(self::fileInventory()),
            'pacs_studies' => $pacs ? count($pacs['studies']) : null, 'pacs_instances' => $pacs ? count($pacs['instances']) : null];
    }

    /**
     * Restablece el demo. Con $apply=false solo dice qué haría (no cambia nada).
     *
     * @return array<string, mixed> resumen
     */
    public static function run(Connection $db, bool $apply): array
    {
        if (($why = self::guards($db, true)) !== []) {
            throw new RuntimeException(implode(' ', $why));
        }
        $snap = DemoSnapshot::fromConfig();
        $m = $snap->manifest();

        // El PACS se revisa antes de tocar la base: si no es el del demo, no se cambia nada.
        $pacsPlan = null;
        if (DemoPacsCleaner::configured()) {
            $pacsPlan = (new DemoPacsCleaner)->clean((array) ($m['pacs'] ?? []), false);
        }
        $files = self::filesToRemove((array) ($m['files'] ?? []));
        if (! $apply) {
            return ['apply' => false, 'files' => count($files), 'pacs' => self::pacsCounts($pacsPlan),
                'weeks' => DemoSnapshot::shiftWeeks(CarbonImmutable::parse((string) $m['captured_at']), CarbonImmutable::now())];
        }

        $lock = fopen(self::stateFile().'.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Ya hay una limpieza del demo en curso.');
        }
        try {
            $prev = self::state();
            // ANTES de restaurar: sus filas apuntan con llave foránea a tablas de la foto (estudios, consentimientos);
            // dejarlas haría fallar la restauración (SQLite) o quedarían huérfanas (MySQL).
            $emptied = self::emptyGenerated($db, array_keys((array) $m['tables']));
            $db_ = $snap->restore($db, null, ['weeks' => $prev['weeks'] ?? null, 'checksums' => (array) ($prev['checksums'] ?? [])]);
            foreach ($files as $path) {
                @unlink($path);
            }
            self::removeEmptyDirs();
            if ($pacsPlan !== null) {
                $pacsPlan = (new DemoPacsCleaner)->clean((array) ($m['pacs'] ?? []), true);
            }
            $cache = self::clearCache();
            ColaboracionDepurar::pruneDatabaseCache();
            $summary = [
                'apply' => true,
                'rows_removed' => array_sum(array_map(fn ($r) => max(0, $r[0] - $r[1]), $db_['tables'])),
                'tables' => count($db_['tables']),
                'unchanged_tables' => $db_['unchanged'],
                'skipped_tables' => $db_['skipped'],
                'emptied_tables' => $emptied,
                'weeks' => $db_['weeks'],
                'files' => count($files),
                'pacs' => self::pacsCounts($pacsPlan),
                'cache' => $cache,
            ];
            self::saveState(['last_reset_at' => now()->toIso8601String(), 'summary' => $summary, 'weeks' => $db_['weeks'], 'checksums' => $db_['checksums']]);

            return $summary;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Vacía las tablas de `demo.restablecer.vaciar` que la foto no trae (nacieron después de capturarla, p. ej. las
     * ilustraciones para paciente). Lo que hay en ellas lo generaron los visitantes: la siembra no las llena.
     *
     * @param  list<string>  $inSnapshot
     * @return array<string, int> tabla => filas borradas
     */
    private static function emptyGenerated(Connection $db, array $inSnapshot): array
    {
        $out = [];
        foreach ((array) config('demo.restablecer.vaciar', []) as $table) {
            $table = (string) $table;
            if ($table === '' || in_array($table, $inSnapshot, true) || ! $db->getSchemaBuilder()->hasTable($table)) {
                continue;
            }
            $out[$table] = $db->table($table)->delete();
        }

        return $out;
    }

    private static function pacsCounts(?array $plan): ?array
    {
        return $plan === null ? null : ['studies' => count($plan['studies']), 'series' => count($plan['series']),
            'instances' => count($plan['instances']), 'present' => round((float) $plan['present'], 3)];
    }

    // ── Archivos ─────────────────────────────────────────────────────────────────────────────────────────

    /** Carpetas donde quedan las subidas de los visitantes (absolutas). @return list<string> */
    public static function uploadDirs(): array
    {
        $root = rtrim(storage_path('app/private'), '/');
        $dirs = array_map(fn ($d) => str_starts_with((string) $d, '/') ? (string) $d : $root.'/'.trim((string) $d, '/'),
            (array) config('demo.restablecer.carpetas', []));
        $dirs[] = rtrim((string) config('viewer.local_objects_path'), '/');

        return array_values(array_unique(array_filter($dirs, fn ($d) => $d !== '' && $d !== '/' && $d !== $root)));
    }

    /** @return list<string> carpetas temporales (se vacían por antigüedad) */
    public static function tmpDirs(): array
    {
        return array_values(array_filter(array_map(fn ($d) => str_starts_with((string) $d, '/') ? (string) $d : storage_path(trim((string) $d, '/')),
            (array) config('demo.restablecer.temporales', []))));
    }

    /** @return list<string> rutas relativas a storage/ de lo que hay hoy en las carpetas de subidas */
    public static function fileInventory(): array
    {
        $base = rtrim(storage_path(), '/').'/';
        $out = [];
        foreach (self::uploadDirs() as $dir) {
            if (! is_dir($dir)) {
                continue;
            }
            foreach (File::allFiles($dir, true) as $f) {
                $out[] = str_starts_with($f->getPathname(), $base) ? substr($f->getPathname(), strlen($base)) : $f->getPathname();
            }
        }
        sort($out);

        return $out;
    }

    /** @param list<string> $keep @return list<string> rutas absolutas */
    private static function filesToRemove(array $keep): array
    {
        $base = rtrim(storage_path(), '/').'/';
        $keep = array_flip($keep);
        $out = [];
        foreach (self::fileInventory() as $rel) {
            if (! isset($keep[$rel])) {
                $out[] = str_starts_with($rel, '/') ? $rel : $base.$rel;
            }
        }
        $limit = time() - self::TMP_GRACE_SECONDS;
        foreach (self::tmpDirs() as $dir) {
            if (is_dir($dir)) {
                foreach (File::allFiles($dir, true) as $f) {
                    if ($f->getMTime() < $limit) {
                        $out[] = $f->getPathname();
                    }
                }
            }
        }

        return $out;
    }

    private static function removeEmptyDirs(): void
    {
        foreach (array_merge(self::uploadDirs(), self::tmpDirs()) as $dir) {
            if (! is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                if ($f->isDir()) {
                    @rmdir($f->getPathname()); // solo si quedó vacía
                }
            }
        }
    }

    // ── Caché ────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Vacía la caché de la app: cuotas del día, foto de la colaboración, ligas de UID de los ZIP retirados, límites
     * de peticiones y metadatos del visor. Solo si el almacén es de esta instalación (base de datos, archivo o
     * arreglo); en Redis o Memcached podría ser compartido, así que solo se olvidan las llaves conocidas.
     */
    private static function clearCache(): string
    {
        $store = (string) config('cache.default');
        $driver = (string) config("cache.stores.{$store}.driver");
        if (in_array($driver, ['database', 'file', 'array'], true)) {
            Cache::store($store)->flush();

            return "vaciada ({$driver})";
        }

        return "sin vaciar ({$driver}: puede ser compartido); las cuotas vencen solas en 24 horas";
    }
}
