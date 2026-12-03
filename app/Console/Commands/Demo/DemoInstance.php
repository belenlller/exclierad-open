<?php

namespace App\Console\Commands\Demo;

use Dotenv\Dotenv;
use Illuminate\Support\Facades\File;

/**
 * Rutas, puerto y variables de UN demo local de prospecto (lo usan demo:montar y demo:servir).
 *
 * Todo lo del demo vive en carpetas que no entran a git ni al deploy:
 *   database/demos/<slug>.sqlite · database/demos/<slug>.env · database/demos/<slug>/storage
 *   public/brands/<slug>/ · config/brands/<slug>.json · database/demos/puertos.json
 */
final class DemoInstance
{
    public const FIRST_PORT = 8101;

    /** Archivo del paquete → nombre publicado en public/brands/<slug>/ y variable que lo usa. */
    private const BRAND_FILES = [
        'logo' => ['logo.png', 'BRAND_LOGO'],
        'logo_dark' => ['logo-oscuro.png', 'BRAND_LOGO_DARK'],
        'favicon' => ['favicon.png', 'BRAND_FAVICON'],
    ];

    public function __construct(public readonly string $slug) {}

    public static function validSlug(string $slug): bool
    {
        return (bool) preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug);
    }

    public function dir(): string
    {
        return database_path('demos');
    }

    public function databasePath(): string
    {
        return $this->dir()."/{$this->slug}.sqlite";
    }

    public function envPath(): string
    {
        return $this->dir()."/{$this->slug}.env";
    }

    public function storagePath(): string
    {
        return $this->dir()."/{$this->slug}/storage";
    }

    public function packagePath(): string
    {
        return config_path("brands/{$this->slug}.json");
    }

    public function brandDir(): string
    {
        return public_path("brands/{$this->slug}");
    }

    public function prepareDirectories(): void
    {
        foreach ([
            $this->dir(), config_path('brands'), $this->brandDir(),
            $this->storagePath().'/app/public', $this->storagePath().'/framework/cache/data',
            $this->storagePath().'/framework/sessions', $this->storagePath().'/framework/views',
            $this->storagePath().'/logs',
        ] as $d) {
            File::ensureDirectoryExists($d);
        }
    }

    /**
     * Copia los logos del paquete con nombres fijos. Devuelve [clave => ruta relativa a public/].
     *
     * @param  array<string, string>  $archivos  clave (logo|logo_dark|favicon) → archivo dentro del paquete
     */
    public function copyBrandFiles(string $origen, array $archivos): array
    {
        $copiados = [];
        foreach (self::BRAND_FILES as $clave => [$destino]) {
            $fuente = isset($archivos[$clave]) ? "{$origen}/".basename($archivos[$clave]) : null;
            if ($fuente !== null && is_file($fuente)) {
                File::copy($fuente, $this->brandDir()."/{$destino}");
                $copiados[$clave] = "brands/{$this->slug}/{$destino}";
            } else {
                File::delete($this->brandDir()."/{$destino}"); // un logo retirado del paquete no se queda
            }
        }

        return $copiados;
    }

    /** Puerto del demo: el pedido, el ya registrado o el siguiente libre. Se registra en puertos.json. */
    public function assignPort(?int $pedido): int
    {
        $archivo = $this->dir().'/puertos.json';
        $puertos = is_file($archivo) ? (array) json_decode(File::get($archivo), true) : [];

        $otro = $pedido ? array_search($pedido, $puertos, true) : false;
        if ($otro !== false && $otro !== $this->slug) {
            throw new \RuntimeException("El puerto {$pedido} ya es del demo «{$otro}».");
        }

        $puerto = $pedido ?: ($puertos[$this->slug] ?? null);
        if (! $puerto) {
            $puerto = self::FIRST_PORT;
            while (in_array($puerto, $puertos, true)) {
                $puerto++;
            }
        }

        $puertos[$this->slug] = $puerto;
        ksort($puertos);
        File::put($archivo, json_encode($puertos, JSON_PRETTY_PRINT));

        return $puerto;
    }

    /**
     * Variables del demo. La marca es 100 % del prospecto: BRAND_VENDOR vacío oculta al proveedor.
     * BRAND_LEGAL_FOOTER no se toca (es la leyenda NOM-004, no la razón social).
     *
     * @param  array<string, string>  $logos  clave → ruta relativa a public/
     * @return array<string, string>
     */
    public function buildEnv(array $paquete, array $logos, int $puerto): array
    {
        $m = $paquete['marca'];
        $anterior = $this->readEnv();

        $env = [
            'APP_NAME' => $m['clinic_short'],
            // Llave propia por demo, estable entre montajes (cambiarla invalidaría sesiones y tokens).
            'APP_KEY' => $anterior['APP_KEY'] ?? 'base64:'.base64_encode(random_bytes(32)),
            'APP_ENV' => 'local',
            'APP_DEBUG' => 'false',
            'APP_URL' => "http://127.0.0.1:{$puerto}",
            'DEMO_SLUG' => $this->slug,
            'DEMO_PORT' => (string) $puerto,
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $this->databasePath(),
            'LARAVEL_STORAGE_PATH' => $this->storagePath(),
            // Cookies no se separan por puerto: sin nombre propio, dos demos en el mismo navegador se pisan.
            'SESSION_COOKIE' => str_replace('-', '_', $this->slug).'_session',
            'CACHE_PREFIX' => str_replace('-', '_', $this->slug).'_',
            // Cuentas demo con el nombre del prospecto, no del producto (DemoAccess::email()).
            'DEMO_EMAIL_DOMAIN' => "{$this->slug}.demo",
            // Faker no trae es_MX y cae a en_US ("Berry Gerhold Moen"); es_ES da nombres en español.
            'APP_FAKER_LOCALE' => 'es_ES',
            'MAIL_MAILER' => 'log',
            // Sin PACS externo: el visor usa los DICOM locales del demo. Vacío explícito para que un
            // PACS configurado en el .env de la instalación nunca se cuele en un demo de prospecto.
            'PACS_ORTHANC_URL' => '',
            'PACS_ORTHANC_USER' => '',
            'PACS_ORTHANC_PASSWORD' => '',
            'BRAND_PRODUCT' => $m['product'],
            'BRAND_TAGLINE' => $m['tagline'] ?? '',
            'BRAND_VENDOR' => $m['vendor'] ?? '',
            'BRAND_CLINIC_NAME' => $m['clinic_name'],
            'BRAND_CLINIC_SHORT' => $m['clinic_short'],
            'BRAND_COLOR_PRIMARY' => $m['color_primary'],
            'BRAND_COLOR_NAV' => $m['color_nav'],
            'BRAND_COLOR_ACCENT' => $m['color_accent'] ?? '',
            'BRAND_CONTACT_PHONE' => $m['contact_phone'] ?? '',
            'BRAND_CONTACT_EMAIL' => $m['contact_email'] ?? '',
            'BRAND_ADDRESS' => $m['address'] ?? '',
            'BRAND_DEFAULT_STATE' => 'CHIHUAHUA',
            'BRAND_DEFAULT_MUNICIPALITY' => 'CHIHUAHUA',
        ];
        foreach (self::BRAND_FILES as $clave => [, $variable]) {
            $env[$variable] = $logos[$clave] ?? '';
        }

        return array_map(fn ($v) => (string) $v, $env);
    }

    /** @param  array<string, string>  $env */
    public function writeEnv(array $env): void
    {
        $lineas = ["# Demo local de prospecto «{$this->slug}». Lo escribe demo:montar; no editar a mano.", ''];
        foreach ($env as $k => $v) {
            $lineas[] = $k.'="'.addcslashes($v, '"\\$').'"';
        }
        File::put($this->envPath(), implode("\n", $lineas)."\n");
    }

    /** @return array<string, string> */
    public function readEnv(): array
    {
        return is_file($this->envPath()) ? Dotenv::parse(File::get($this->envPath())) : [];
    }

    /** Crea la base si no existe (o la rehace conservando la anterior). Devuelve true si es nueva. */
    public function prepareDatabase(bool $rehacer): bool
    {
        $db = $this->databasePath();
        if (is_file($db) && ! $rehacer) {
            return false;
        }
        if (is_file($db)) {
            File::move($db, $db.'.bak-'.date('Ymd-His'));
        }
        File::put($db, '');

        return true;
    }
}
