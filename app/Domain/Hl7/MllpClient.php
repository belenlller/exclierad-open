<?php

namespace App\Domain\Hl7;

/**
 * Emisor MLLP: abre la conexión, manda un mensaje y espera su ACK (modo de acuse original).
 * Lanza MllpTransportException si no hay conexión, se agota el tiempo o la respuesta no llega
 * completa: esos casos se reintentan; un ACK de error no.
 */
final class MllpClient implements MllpSender
{
    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly int $timeoutSeconds = 10,
    ) {}

    /** Manda el mensaje y regresa el texto del ACK recibido. */
    public function send(string $message): string
    {
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client("tcp://{$this->host}:{$this->port}", $errno, $errstr, $this->timeoutSeconds);
        if ($sock === false) {
            throw new MllpTransportException("Sin conexión con {$this->host}:{$this->port} ({$errstr}).");
        }
        try {
            stream_set_timeout($sock, $this->timeoutSeconds);
            $frame = Mllp::frame($message);
            $written = 0;
            while ($written < strlen($frame)) {
                $n = @fwrite($sock, substr($frame, $written));
                if ($n === false || $n === 0) {
                    throw new MllpTransportException('La conexión se cerró al enviar.');
                }
                $written += $n;
            }

            $buffer = '';
            $deadline = microtime(true) + $this->timeoutSeconds;
            while (microtime(true) < $deadline) {
                $chunk = fread($sock, 65536);
                if ($chunk === false) {
                    break;
                }
                if ($chunk === '') {
                    if (feof($sock)) {
                        break;
                    }
                    if (stream_get_meta_data($sock)['timed_out'] ?? false) {
                        break;
                    }

                    continue;
                }
                $buffer .= $chunk;
                $frames = Mllp::extract($buffer);
                if ($frames !== []) {
                    return $frames[0];
                }
            }

            throw new MllpTransportException('Sin ACK del destino en '.$this->timeoutSeconds.' s.');
        } finally {
            fclose($sock);
        }
    }
}
