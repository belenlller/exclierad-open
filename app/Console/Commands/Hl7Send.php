<?php

namespace App\Console\Commands;

use App\Domain\Hl7\Outbound\Dispatcher;
use Illuminate\Console\Command;

/** Manda la cola de salida HL7 (ORU/ORM) por MLLP, con reintentos. Corre cada minuto con el programador. */
class Hl7Send extends Command
{
    protected $signature = 'hl7:enviar
        {--loop : No termina; revisa la cola cada --every segundos}
        {--every=10 : Segundos entre vueltas con --loop}';

    protected $description = 'Envía los mensajes HL7 pendientes por MLLP y guarda su ACK';

    public function handle(): int
    {
        if (! config('hl7.enabled')) {
            $this->warn('La interfaz HL7 está apagada (HL7_ENABLED=false).');

            return self::SUCCESS;
        }
        $running = true;
        if ($this->option('loop') && function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, function () use (&$running) { $running = false; });
            pcntl_signal(SIGINT, function () use (&$running) { $running = false; });
        }
        do {
            $stats = app(Dispatcher::class)->run();
            if (array_sum($stats) > 0) {
                $this->line(now()->format('Y-m-d H:i:s')." enviados {$stats['sent']}, por reintentar {$stats['retry']}, fallidos {$stats['failed']}");
            }
            if (! $this->option('loop')) {
                break;
            }
            for ($i = 0; $i < max(1, (int) $this->option('every')) && $running; $i++) {
                sleep(1);
            }
        } while ($running);

        return self::SUCCESS;
    }
}
