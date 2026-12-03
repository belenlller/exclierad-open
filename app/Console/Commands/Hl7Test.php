<?php

namespace App\Console\Commands;

use App\Domain\Hl7\MllpClient;
use App\Domain\Hl7\MllpTransportException;
use Illuminate\Console\Command;

/** Herramienta de prueba: manda un archivo HL7 a un oyente MLLP y muestra el ACK. */
class Hl7Test extends Command
{
    protected $signature = 'hl7:mandar {archivo : Archivo con el mensaje (segmentos por renglón)} {--host=127.0.0.1} {--port=2575} {--timeout=10}';

    protected $description = 'Manda un mensaje HL7 de un archivo por MLLP y muestra el ACK (pruebas de conexión)';

    public function handle(): int
    {
        $path = (string) $this->argument('archivo');
        if (! is_readable($path)) {
            $this->error("No se puede leer {$path}.");

            return self::FAILURE;
        }
        $text = str_replace(["\r\n", "\n"], "\r", trim((string) file_get_contents($path)))."\r";
        try {
            $ack = (new MllpClient((string) $this->option('host'), (int) $this->option('port'), (int) $this->option('timeout')))->send($text);
        } catch (MllpTransportException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line(str_replace("\r", PHP_EOL, rtrim($ack, "\r")));

        return str_contains($ack, 'MSA|AA') || str_contains($ack, 'MSA|CA') ? self::SUCCESS : self::FAILURE;
    }
}
