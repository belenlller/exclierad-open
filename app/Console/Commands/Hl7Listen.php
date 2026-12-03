<?php

namespace App\Console\Commands;

use App\Domain\Hl7\Inbound\InboundProcessor;
use App\Domain\Hl7\MllpServer;
use App\Models\Hl7Endpoint;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Oyente MLLP de HL7 v2.x (proceso de larga vida; plantilla de launchd en docs/launchd/). Cada mensaje
 * se procesa y se responde con su ACK; todo queda en la bitácora de /integraciones/hl7.
 */
class Hl7Listen extends Command
{
    protected $signature = 'hl7:escuchar
        {--host= : Dirección donde escuchar (por omisión HL7_LISTEN_HOST)}
        {--port= : Puerto (por omisión HL7_LISTEN_PORT, 2575)}
        {--max-seconds= : Termina tras N segundos (pruebas)}';

    protected $description = 'Escucha mensajes HL7 v2.x por MLLP (ADT y órdenes) y responde el ACK';

    public function handle(InboundProcessor $processor): int
    {
        if (! config('hl7.enabled')) {
            $this->error('La interfaz HL7 está apagada (HL7_ENABLED=false).');

            return self::FAILURE;
        }
        $host = (string) ($this->option('host') ?: config('hl7.listen_host'));
        $port = (int) ($this->option('port') ?: config('hl7.listen_port'));

        // Al aceptar, solo las IP de algún origen activo hablan (revisión de seguridad 2.0, H1 y I7): una IP
        // desconocida ni siquiera llega a mandar bytes. En modo abierto (HL7_ACCEPT_UNKNOWN_ORIGINS) no se filtra
        // aquí, pero el origen que se registra solo nace sin IP y no recibe nada hasta que se le den.
        $accept = config('hl7.accept_unknown_origins') ? null : function (?string $peer): bool {
            $ok = Hl7Endpoint::anyInboundAllows($peer);
            DB::disconnect();

            return $ok;
        };
        $server = new MllpServer($host, $port, function (string $message, ?string $peer) use ($processor) {
            $ack = $processor->handle($message, $peer);
            // Larga vida: suelta la conexión a la base entre mensajes para no quedar con una caída.
            DB::disconnect();
            $this->line(now()->format('Y-m-d H:i:s').' '.$peer.' '.$this->summary($message, $ack));

            return $ack;
        }, fn (string $l) => $this->line(now()->format('Y-m-d H:i:s').' '.$l),
            accept: $accept,
            maxClients: (int) config('hl7.max_clients', 20),
            maxMessage: max(1, (int) config('hl7.max_message_kb', 2048)) * 1024,
            writeSeconds: (float) config('hl7.write_timeout', 10),
        );

        $real = $server->listen();
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $server->stop());
            pcntl_signal(SIGINT, fn () => $server->stop());
        }
        $this->info("Escuchando HL7/MLLP en {$host}:{$real}");
        $server->run($this->option('max-seconds') !== null ? (float) $this->option('max-seconds') : null);
        $this->info('Oyente detenido.');

        return self::SUCCESS;
    }

    private function summary(string $message, string $ack): string
    {
        $type = preg_match('/^MSH\|[^|]*\|(?:[^|]*\|){6}([^|]*)/', $message, $m) ? $m[1] : '?';
        $code = preg_match('/MSA\|([A-Z]{2})/', $ack, $a) ? $a[1] : '?';

        return "{$type} → {$code}";
    }
}
