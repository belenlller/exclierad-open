<?php

namespace App\Console\Commands;

use App\Console\Commands\Demo\DemoInstance;
use App\Support\DemoCenters;
use Dotenv\Dotenv;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Prepara UN centro de la red de demostración en el servidor (un solo código, el host elige el centro;
 * ver App\Support\DemoCenters). Escribe `<centros>/<slug>.env` (0600) con la marca del paquete, su base
 * MySQL propia, cookie, caché y almacenamiento propios, PACS y nodo FHIR del demo; copia los logos a
 * public/brands/<slug>/ y el paquete a config/brands/<slug>.json. NO crea la base ni migra: eso lo hace
 * quien despliega con `DEMO_CENTRO=<slug> php artisan migrate --seed ...`.
 *
 * Los secretos compartidos (contraseña de la base, del PACS de demo) llegan en `--comun` (archivo .env
 * 0600); los propios del centro (APP_KEY, contraseña de las cuentas demo, secreto del visor) se generan una
 * vez y se conservan al volver a correr el comando. Nada se imprime.
 */
class DemoRedCentro extends Command
{
    protected $signature = 'demo:red-centro
        {slug : Slug del centro (= subdominio)}
        {--paquete= : Carpeta del paquete de marca (paquete.json + logos). Sin paquete = demo neutral}
        {--centros= : Carpeta de los archivos de variables (DEMO_CENTROS_DIR)}
        {--comun= : Archivo .env 0600 con variables comunes a todos los centros (DB_*, PACS_*, DEMO_*)}
        {--sufijo=.demo.exclie.com : Sufijo del host}
        {--tipo=imagen : imagen | dental | mixto | laboratorio (mixto agrega el enlace a su laboratorio)}';

    protected $description = 'Prepara un centro de la red de demostración (variables, logos y paquete)';

    public function handle(): int
    {
        $slug = (string) $this->argument('slug');
        $centros = rtrim((string) $this->option('centros'), '/');
        if (! preg_match(DemoCenters::SLUG_PATTERN, $slug) || $centros === '' || ! is_dir($centros)) {
            $this->error('Slug inválido o carpeta --centros inexistente.');

            return self::FAILURE;
        }
        $comun = $this->option('comun') ? Dotenv::parse((string) File::get((string) $this->option('comun'))) : [];
        $sufijo = '.'.ltrim((string) $this->option('sufijo'), '.');
        $host = $slug.$sufijo;
        $archivo = "{$centros}/{$slug}.env";
        $anterior = is_file($archivo) ? Dotenv::parse((string) File::get($archivo)) : [];

        $demo = new DemoInstance($slug);
        $paqueteDir = rtrim((string) $this->option('paquete'), '/');
        $marca = [];
        $fuentes = [];
        if ($paqueteDir !== '') {
            $paquete = json_decode((string) File::get("{$paqueteDir}/paquete.json"), true, flags: JSON_THROW_ON_ERROR);
            if (($paquete['slug'] ?? null) !== $slug) {
                $this->error('El slug del paquete no coincide.');

                return self::FAILURE;
            }
            // Sin contacto real del centro en el demo (impresos, 404, aviso de privacidad): quien vea un PDF o una
            // pantalla no debe llamar ni escribir al centro por algo que es ficticio (hallazgo del betatester).
            $paquete['marca']['contact_phone'] = null;
            $paquete['marca']['contact_email'] = null;
            foreach ($paquete['sucursales'] ?? [] as $i => $suc) {
                $paquete['sucursales'][$i]['telefono'] = null;
            }
            File::ensureDirectoryExists(config_path('brands'));
            File::ensureDirectoryExists($demo->brandDir());
            $logos = $demo->copyBrandFiles($paqueteDir, $paquete['marca']['archivos'] ?? []);
            File::put($demo->packagePath(), json_encode($paquete, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $marca = $demo->buildEnv($paquete, $logos, 0);
            // Solo las URL públicas: las notas de la investigación (p. ej. «el dominio no resuelve») no se publican.
            $url = fn ($t) => preg_match('#https?://[^\s)]+#', (string) $t, $m) ? rtrim($m[0], '.,;') : null;
            $fuentes = array_values(array_filter([
                ($w = $url($paquete['fuentes']['web'] ?? null)) ? 'Sitio web: '.$w : null,
                ...array_map(fn ($r) => ($u = $url($r)) ? 'Redes: '.$u : null, (array) ($paquete['fuentes']['redes'] ?? [])),
            ]));
        }

        $storage = "{$centros}/{$slug}/storage";
        foreach (['app/public', 'app/private', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs'] as $d) {
            File::ensureDirectoryExists("{$storage}/{$d}");
        }

        $propio = fn (string $k, int $bytes = 24) => $anterior[$k] ?? rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
        $base = 'demo_rad_'.str_replace('-', '_', $slug);
        $env = array_merge(
            // Marca del paquete (sin las variables locales de demo:montar que aquí no aplican).
            array_diff_key($marca, array_flip(['APP_ENV', 'APP_URL', 'DEMO_PORT', 'DB_CONNECTION', 'DB_DATABASE', 'LARAVEL_STORAGE_PATH', 'APP_KEY'])),
            $comun,
            [
                'APP_NAME' => $marca['APP_NAME'] ?? 'ExclieRAD',
                'APP_KEY' => $anterior['APP_KEY'] ?? 'base64:'.base64_encode(random_bytes(32)),
                'APP_ENV' => 'production',
                'APP_DEBUG' => 'false',
                'APP_URL' => "https://{$host}",
                'APP_TIMEZONE' => 'America/Chihuahua',
                'APP_FAKER_LOCALE' => 'es_ES',
                'DEMO_SLUG' => $slug,
                'DEMO_RED' => 'true',
                'DEMO_FUENTES' => implode(' | ', $fuentes),
                'DEMO_LAB_URL' => $this->option('tipo') === 'mixto' ? "https://lab-{$slug}{$sufijo}" : '',
                'DEMO_EMAIL_DOMAIN' => "{$slug}.demo",
                'DEMO_USERS_PASSWORD' => $propio('DEMO_USERS_PASSWORD', 12),
                'DB_CONNECTION' => 'mysql',
                'DB_DATABASE' => $base,
                'SESSION_DRIVER' => 'database',
                'SESSION_COOKIE' => str_replace('-', '_', $slug).'_session',
                'SESSION_SECURE_COOKIE' => 'false',
                'CACHE_STORE' => 'database',
                'CACHE_PREFIX' => str_replace('-', '_', $slug).'_',
                'QUEUE_CONNECTION' => 'sync',
                'SCOUT_DRIVER' => 'database',
                'SCOUT_QUEUE' => 'false',
                'MAIL_MAILER' => 'log',
                'LOG_CHANNEL' => 'single',
                'LOG_LEVEL' => 'warning',
                'PACS_VIEWER_SECRET' => $propio('PACS_VIEWER_SECRET', 32),
                'FHIR_ENABLED' => 'true',
                'FHIR_CONSENT_MODE' => 'demo',
                'VERIFICAMEX_SIMULADO' => 'true',
                // Impresos y pantallas: contacto del demo (retiro) y leyenda de demostración en vez de la NOM-004.
                'BRAND_CONTACT_PHONE' => '',
                'BRAND_CONTACT_EMAIL' => (string) ($comun['DEMO_PRIVACY_EMAIL'] ?? 'privacidad@exclie.com'),
                'BRAND_LEGAL_FOOTER' => 'DEMOSTRACIÓN SIN VALIDEZ CLÍNICA: documento generado con datos ficticios en un demo no oficial; no es un documento del centro.',
                'VERIFICAMEX_TOKEN' => '',
            ],
        );

        $lineas = ["# Centro «{$slug}» de la red de demostración ({$host}). Lo escribe demo:red-centro; no editar a mano.", ''];
        foreach ($env as $k => $v) {
            $lineas[] = $k.'="'.addcslashes((string) $v, '"\\$').'"';
        }
        File::put($archivo, implode("\n", $lineas)."\n");
        @chmod($archivo, 0600);

        $this->info("{$host}: variables listas (base {$base}).");

        return self::SUCCESS;
    }
}
