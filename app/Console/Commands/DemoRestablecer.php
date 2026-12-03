<?php

namespace App\Console\Commands;

use App\Domain\Demo\DemoReset;
use App\Domain\Demo\DemoSnapshot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Limpieza periódica del demo público (la nota de diseño interna, «Limpieza periódica»).
 *
 *   php artisan demo:restablecer --capturar   foto base, justo después de sembrar (y después de cambiar la configuración
 *                                             como administrador real del demo)
 *   php artisan demo:restablecer --simular    dice qué haría, sin cambiar nada
 *   php artisan demo:restablecer              restablece ahora
 *   php artisan demo:restablecer --si-toca    restablece solo si ya pasó el intervalo (lo que corre el programador)
 *
 * Se niega fuera del demo: sin DEMO_PUBLICO, con clinic_live, con otra base que la de DEMO_RESTABLECER_BASE o con
 * cuentas que no son del demo (App\Domain\Demo\DemoReset::guards).
 */
class DemoRestablecer extends Command
{
    protected $signature = 'demo:restablecer
        {--capturar : Guarda la foto base del demo (la base sembrada, los archivos y el inventario del PACS)}
        {--simular : Dice qué haría sin cambiar nada}
        {--si-toca : Solo si ya pasó DEMO_RESTABLECER_HORAS desde la última limpieza}';

    protected $description = 'Regresa el demo público a su estado sembrado (base, archivos, cachés, colaboración y PACS del demo)';

    public function handle(): int
    {
        $db = DB::connection();
        try {
            if ($this->option('capturar')) {
                $r = DemoReset::capture($db);
                $this->info("Foto base guardada en ".DemoSnapshot::fromConfig()->dir().": {$r['tables']} tablas, {$r['rows']} filas, {$r['files']} archivos"
                    .($r['pacs_studies'] !== null ? ", PACS: {$r['pacs_studies']} estudios y {$r['pacs_instances']} instancias protegidas." : '; sin PACS del demo configurado.'));

                return self::SUCCESS;
            }
            if ($this->option('si-toca') && ! DemoReset::due()) {
                // Fuera del demo tampoco toca: el programador lo llama siempre y aquí no hace nada.
                $next = DemoReset::scheduledAt();
                $this->line(DemoReset::enabled() && $next ? 'Aún no toca; la próxima limpieza es '.$next->toIso8601String().'.' : 'La limpieza periódica no está activa aquí.');

                return self::SUCCESS;
            }
            $apply = ! $this->option('simular');
            $r = DemoReset::run($db, $apply);
            $pacs = $r['pacs'] === null ? 'PACS sin configurar (no se tocó)'
                : "PACS: {$r['pacs']['studies']} estudios, {$r['pacs']['series']} series y {$r['pacs']['instances']} instancias ".($apply ? 'retirados' : 'por retirar');
            if (! $apply) {
                $this->info("Simulación: {$r['files']} archivos por borrar; {$pacs}; fechas corridas {$r['weeks']} semana(s). No se cambió nada.");

                return self::SUCCESS;
            }
            $this->info("Demo restablecido: {$r['rows_removed']} filas de más retiradas en {$r['tables']} tablas ({$r['unchanged_tables']} sin cambios, no se tocaron), {$r['files']} archivos borrados, {$pacs}; "
                ."fechas corridas {$r['weeks']} semana(s); caché {$r['cache']}.");
            if (($r['emptied_tables'] ?? []) !== []) {
                $this->line('Vaciadas (lo generaron los visitantes y no están en la foto): '
                    .implode(', ', array_map(fn ($t, $n) => "{$t} ({$n})", array_keys($r['emptied_tables']), $r['emptied_tables'])));
            }
            $skipped = array_values(array_diff($r['skipped_tables'], array_keys($r['emptied_tables'] ?? [])));
            if ($skipped !== []) {
                $this->warn('Tablas nuevas desde la foto, sin tocar (vuelve a capturar): '.implode(', ', $skipped));
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('No se restableció el demo: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
