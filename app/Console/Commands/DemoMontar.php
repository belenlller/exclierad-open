<?php

namespace App\Console\Commands;

use App\Console\Commands\Demo\DemoInstance;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Monta en LOCAL el demo de un prospecto con su marca, a partir de su paquete
 * (`<desde>/<slug>/paquete.json` + logos), armado fuera del repo con datos públicos del prospecto.
 *
 * Cada demo es una instalación aislada sobre este mismo código:
 *  - base propia `database/demos/<slug>.sqlite` y almacenamiento propio `database/demos/<slug>/storage`;
 *  - variables propias en `database/demos/<slug>.env` (BRAND_*, base, puerto, cookie y caché por slug),
 *    que `demo:servir` exporta al proceso; nunca toca el `.env` de la instalación;
 *  - logos en `public/brands/<slug>/` y copia del paquete en `config/brands/<slug>.json`.
 * Nada de eso entra a git ni al deploy (ver .gitignore); el paquete real vive fuera del repo.
 *
 * Siembra: `ProspectoDemoSeeder` (demostración 100 % ficticia con el catálogo del paquete).
 * Si la base ya existe solo corre migraciones aditivas; `--rehacer` la vuelve a crear y conserva
 * la anterior como `.bak-<fecha>`.
 */
class DemoMontar extends Command
{
    protected $signature = 'demo:montar
        {slug : Slug del paquete (carpeta dentro de --desde)}
        {--desde= : Carpeta con los paquetes (…/Investigacion de Laboratorios/demos/paquetes); o DEMO_PAQUETES_DIR}
        {--puerto= : Puerto local; por defecto el ya registrado o el siguiente libre desde 8101}
        {--rehacer : Vuelve a crear la base del demo (la anterior se conserva como .bak)}
        {--forzar : Monta aunque el paquete esté marcado en pausa}';

    protected $description = 'Monta en local el demo de un prospecto con su marca (base, logos y variables propias)';

    public function handle(): int
    {
        $slug = (string) $this->argument('slug');
        if (! DemoInstance::validSlug($slug)) {
            $this->error("Slug inválido: «{$slug}» (solo minúsculas, números y guiones).");

            return self::FAILURE;
        }

        $desde = rtrim((string) ($this->option('desde') ?: env('DEMO_PAQUETES_DIR', '')), '/');
        $origen = "{$desde}/{$slug}";
        if ($desde === '' || ! is_file("{$origen}/paquete.json")) {
            $this->error("No encuentro {$origen}/paquete.json. Indica la carpeta de paquetes con --desde.");

            return self::FAILURE;
        }

        $paquete = json_decode(File::get("{$origen}/paquete.json"), true, flags: JSON_THROW_ON_ERROR);
        if (($paquete['slug'] ?? null) !== $slug) {
            $this->error('El slug del paquete no coincide con la carpeta.');

            return self::FAILURE;
        }
        if (($paquete['en_pausa'] ?? false) && ! $this->option('forzar')) {
            $this->warn("El paquete «{$slug}» está en pausa:");
            foreach ($paquete['pendientes'] ?? [] as $p) {
                $this->line("  · {$p}");
            }
            $this->line('Usa --forzar si de todos modos quieres montarlo.');

            return self::FAILURE;
        }

        $demo = new DemoInstance($slug);
        $demo->prepareDirectories();

        // 1. Logos → public/brands/<slug>/ (nombres fijos; los que falten se omiten).
        $logos = $demo->copyBrandFiles($origen, $paquete['marca']['archivos'] ?? []);

        // 2. Copia del paquete para el seeder.
        File::put($demo->packagePath(), json_encode($paquete, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        // 3. Puerto y variables del demo.
        $puerto = $demo->assignPort($this->option('puerto') !== null ? (int) $this->option('puerto') : null);
        $env = $demo->buildEnv($paquete, $logos, $puerto);
        $demo->writeEnv($env);

        // 4. Base: nueva (o rehecha) → migrar y sembrar; existente → solo migraciones aditivas.
        $nueva = $demo->prepareDatabase((bool) $this->option('rehacer'));
        $args = $nueva
            ? ['migrate', '--force', '--seed', '--seeder=Database\\Seeders\\ProspectoDemoSeeder']
            : ['migrate', '--force'];

        $this->info(($nueva ? 'Creando y sembrando' : 'Actualizando').' la base de '.$paquete['marca']['clinic_name'].'…');
        $proceso = new Process([PHP_BINARY, base_path('artisan'), ...$args, '--no-interaction'], base_path(), $env); // variables del demo ganan al .env de la instalación
        $proceso->setTimeout(900);
        $proceso->run(fn ($tipo, $salida) => $this->output->write($salida));
        if (! $proceso->isSuccessful()) {
            $this->error('Falló la preparación de la base; el demo no quedó listo.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->info("Demo listo: {$paquete['marca']['clinic_name']}");
        $this->line("  URL:      {$env['APP_URL']}");
        $this->line("  Arrancar: php artisan demo:servir {$slug}");
        $this->line('  Logos:    '.(count($logos) ? implode(', ', array_keys($logos)) : 'ninguno (logotipo tipográfico)'));
        if (! empty($paquete['pendientes'])) {
            $this->warn('  Pendientes del paquete:');
            foreach ($paquete['pendientes'] as $p) {
                $this->line('    · '.Str::limit($p, 140));
            }
        }

        return self::SUCCESS;
    }
}
