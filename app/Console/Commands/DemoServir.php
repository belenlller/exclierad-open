<?php

namespace App\Console\Commands;

use App\Console\Commands\Demo\DemoInstance;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * Arranca en LOCAL el demo de un prospecto ya montado (`demo:montar`), con sus variables exportadas
 * al proceso. Usa el servidor integrado de PHP con el mismo router que `artisan serve`, pero sin
 * `artisan serve`: ese comando vacía las variables del `.env` en el proceso hijo y se perdería la marca.
 * Ctrl+C lo detiene.
 */
class DemoServir extends Command
{
    protected $signature = 'demo:servir {slug : Slug del demo montado} {--workers=4 : Procesos del servidor (el visor DICOM pide muchos recursos a la vez)}';

    protected $description = 'Arranca en local el demo de un prospecto ya montado';

    public function handle(): int
    {
        $slug = (string) $this->argument('slug');
        $demo = new DemoInstance($slug);
        $env = DemoInstance::validSlug($slug) ? $demo->readEnv() : [];
        if (! $env || ! is_file($demo->databasePath())) {
            $this->error("El demo «{$slug}» no está montado. Corre primero: php artisan demo:montar {$slug} --desde=…");

            return self::FAILURE;
        }

        $puerto = (int) $env['DEMO_PORT'];
        $env['PHP_CLI_SERVER_WORKERS'] = (string) max(1, (int) $this->option('workers'));

        $this->info("{$env['BRAND_CLINIC_NAME']} → {$env['APP_URL']}  (Ctrl+C para detener)");

        $router = base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php');
        $servidor = new Process([PHP_BINARY, '-S', "127.0.0.1:{$puerto}", $router], public_path(), $env);
        $servidor->setTimeout(null);
        $servidor->run(fn ($tipo, $salida) => $this->output->write($salida));

        return $servidor->isSuccessful() ? self::SUCCESS : self::FAILURE;
    }
}
