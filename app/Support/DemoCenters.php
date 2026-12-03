<?php

namespace App\Support;

use Illuminate\Foundation\Application;
use Illuminate\Support\Env;

/**
 * Red de demostración: UN código, muchos centros. El host elige el centro (`<slug>.<sufijo>`) y, con
 * él, su archivo de variables (`<DEMO_CENTROS_DIR>/<slug>.env`: marca BRAND_*, base propia, cookie,
 * caché y almacenamiento propios). Se decide ANTES de cargar la configuración, así que todo lo que
 * ya lee variables (marca, base, PACS, nodo FHIR) funciona igual que en una instalación sola.
 *
 * Solo se enciende si el proceso trae DEMO_CENTROS_DIR (pool de PHP-FPM del demo o la consola).
 * Sin esa variable la app es una instalación normal y esta clase no hace nada: rad.exclie.com
 * o cualquier cliente con su propio `.env` no cambian.
 *
 *  - Web: el host debe terminar en DEMO_HOST_SUFFIX (p. ej. `.demo.exclie.com`) y tener su archivo; si
 *    no, 404 sin pistas. Nunca hay un centro «por defecto»: un host desconocido no cae en otro centro.
 *  - Consola: `DEMO_CENTRO=<slug> php artisan ...` corre el comando sobre ese centro.
 */
final class DemoCenters
{
    public const SLUG_PATTERN = '/^[a-z0-9]+(-[a-z0-9]+)*$/';

    public static function dir(): ?string
    {
        $dir = self::server('DEMO_CENTROS_DIR');

        return $dir !== null && $dir !== '' ? rtrim($dir, '/') : null;
    }

    /** Slug del centro a partir de un host (`centro-norte.demo.exclie.com` → `centro-norte`), o null. */
    public static function slugForHost(string $host, string $suffix): ?string
    {
        $host = strtolower(rtrim(trim($host), '.'));
        $host = preg_replace('/:\d+$/', '', $host) ?? $host;
        $suffix = strtolower(trim($suffix));
        if ($suffix === '' || $suffix[0] !== '.') {
            $suffix = '.'.ltrim($suffix, '.');
        }
        if (! str_ends_with($host, $suffix)) {
            return null;
        }
        $slug = substr($host, 0, -strlen($suffix));

        return preg_match(self::SLUG_PATTERN, $slug) ? $slug : null;
    }

    /**
     * Elige el archivo de variables del centro antes del arranque. Devuelve el slug elegido (o null si la
     * red de demo no está encendida en este proceso).
     */
    public static function select(Application $app): ?string
    {
        $dir = self::dir();
        if ($dir === null) {
            return null;
        }

        if (PHP_SAPI === 'cli') {
            $slug = self::server('DEMO_CENTRO');
            if ($slug === null || $slug === '') {
                return null; // consola sin centro: la instalación base (p. ej. `artisan test`)
            }
        } else {
            $slug = self::slugForHost((string) ($_SERVER['HTTP_HOST'] ?? ''), (string) self::server('DEMO_HOST_SUFFIX'));
        }

        if ($slug === null || ! preg_match(self::SLUG_PATTERN, $slug) || ! is_file("{$dir}/{$slug}.env")) {
            self::notFound();
        }

        // CRÍTICO con PHP-FPM: un worker atiende peticiones de varios centros. Con putenv() las variables del
        // centro anterior quedarían en el entorno del proceso y, como el repositorio de Laravel es inmutable,
        // el siguiente centro heredaría su base y su llave. Sin putenv solo se usan $_SERVER/$_ENV, que
        // PHP-FPM rehace en cada petición.
        Env::disablePutenv();
        $app->useEnvironmentPath($dir);
        $app->loadEnvironmentFrom("{$slug}.env");
        $storage = "{$dir}/{$slug}/storage";
        if (is_dir($storage)) {
            $app->useStoragePath($storage);
        }

        return $slug;
    }

    private static function server(string $key): ?string
    {
        $v = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return $v === false || $v === null ? null : (string) $v;
    }

    private static function notFound(): never
    {
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "DEMO_CENTRO no válido o sin archivo de variables.\n");
            exit(1);
        }
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        echo "No encontrado.\n";
        exit;
    }
}
