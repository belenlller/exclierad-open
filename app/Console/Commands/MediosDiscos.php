<?php

namespace App\Console\Commands;

use App\Domain\Media\Disc\DiscJobProcessor;
use App\Models\DiscJob;
use Illuminate\Console\Command;

/**
 * Cola de discos DICOM (docs/MEDIOS_DISCOS.md): arma los pendientes, revisa los que están en el robot y
 * limpia las imágenes viejas. Para un LaunchDaemon cada minuto. Salida: solo conteos.
 */
class MediosDiscos extends Command
{
    protected $signature = 'rad:discos
        {--max=5 : Discos que se arman en esta corrida}
        {--limpiar : Borra las carpetas de trabajo de los discos terminados (medios.disc.keep_days días; menos en el demo público)}';

    protected $description = 'Arma los discos DICOM en cola, revisa el robot de quemado y limpia las ISO viejas';

    public function handle(DiscJobProcessor $processor): int
    {
        // Un disco que quedó «armando» más de una hora (proceso muerto) vuelve a la cola.
        DiscJob::where('status', DiscJob::BUILDING)->where('started_at', '<', now()->subHour())
            ->update(['status' => DiscJob::PENDING]);

        $built = 0;
        $failed = 0;
        foreach (DiscJob::where('status', DiscJob::PENDING)->oldest('id')->limit((int) $this->option('max'))->get() as $job) {
            $job = $processor->process($job);
            $job->status === DiscJob::FAILED ? $failed++ : $built++;
        }
        $robot = $processor->pollRobots();
        // Cada disco según la cuota de quien lo pidió (7 días, o menos en el demo público).
        $cleaned = $this->option('limpiar') ? $processor->cleanup() : 0;

        $this->line("armados={$built} errores={$failed} robot_actualizados={$robot} limpiados={$cleaned}");

        return self::SUCCESS;
    }
}
