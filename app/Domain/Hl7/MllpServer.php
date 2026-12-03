<?php

namespace App\Domain\Hl7;

/**
 * Oyente MLLP de larga vida: acepta varias conexiones a la vez (stream_select), separa los marcos y
 * responde a cada mensaje lo que regrese el manejador (el ACK). Se detiene con SIGTERM/SIGINT o
 * con stop().
 *
 * Revisión de seguridad 2.0 (H1, I7 y M2): un filtro opcional decide al aceptar si la IP puede hablar (las de los
 * orígenes dados de alta); hay tope de clientes a la vez y de tamaño por mensaje, y el ACK se escribe con plazo
 * (un cliente que no lee no detiene al oyente, que es de un solo hilo).
 */
final class MllpServer
{
    /** Tamaño máximo de un mensaje (bytes) si no se da otro; más grande se corta la conexión. */
    public const MAX_MESSAGE = 16 * 1024 * 1024;

    private bool $running = false;

    /** @var resource|null */
    private $server = null;

    /**
     * @param  \Closure(string $message, ?string $peerIp): string  $handler
     * @param  \Closure(string $line): void|null  $log
     */
    /**
     * @param  \Closure(?string $peerIp): bool|null  $accept  filtro al aceptar (null = todas)
     */
    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly \Closure $handler,
        private readonly ?\Closure $log = null,
        private readonly int $idleSeconds = 300,
        private readonly ?\Closure $accept = null,
        private readonly int $maxClients = 20,
        private readonly int $maxMessage = self::MAX_MESSAGE,
        private readonly float $writeSeconds = 10.0,
    ) {}

    /** Abre el puerto. Regresa el puerto real (útil con 0 = uno libre). */
    public function listen(): int
    {
        $errno = 0;
        $errstr = '';
        $server = @stream_socket_server("tcp://{$this->host}:{$this->port}", $errno, $errstr);
        if ($server === false) {
            throw new \RuntimeException("No se pudo abrir {$this->host}:{$this->port}: {$errstr}");
        }
        stream_set_blocking($server, false);
        $this->server = $server;
        $name = (string) stream_socket_get_name($server, false);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    public function stop(): void
    {
        $this->running = false;
    }

    /** Ciclo principal. $maxSeconds (pruebas) corta el ciclo pasado ese tiempo. */
    public function run(?float $maxSeconds = null): void
    {
        if ($this->server === null) {
            $this->listen();
        }
        $this->running = true;
        $started = microtime(true);
        /** @var array<int, array{sock: resource, buf: string, peer: ?string, seen: float}> $clients */
        $clients = [];

        while ($this->running) {
            if ($maxSeconds !== null && microtime(true) - $started > $maxSeconds) {
                break;
            }
            $read = [$this->server];
            foreach ($clients as $c) {
                $read[] = $c['sock'];
            }
            $write = $except = null;
            $ready = @stream_select($read, $write, $except, 1, 0);
            if ($ready === false) {
                // Interrumpido por una señal: el ciclo revisa $running.
                continue;
            }

            foreach ($read as $sock) {
                if ($sock === $this->server) {
                    $conn = @stream_socket_accept($this->server, 0, $peerName);
                    if ($conn !== false) {
                        $peer = self::ip($peerName ?? null);
                        if (count($clients) >= max(1, $this->maxClients)) {
                            $this->say('conexión de '.($peerName ?? '?').' rechazada: ya hay '.count($clients).' conectados');
                            fclose($conn);

                            continue;
                        }
                        if ($this->accept !== null && ! ($this->accept)($peer)) {
                            $this->say('conexión de '.($peerName ?? '?').' rechazada: la IP no está en ningún origen');
                            fclose($conn);

                            continue;
                        }
                        stream_set_blocking($conn, false);
                        $clients[(int) $conn] = ['sock' => $conn, 'buf' => '', 'peer' => $peer, 'seen' => microtime(true)];
                        $this->say('conexión de '.($peerName ?? '?'));
                    }

                    continue;
                }
                $id = (int) $sock;
                $chunk = fread($sock, 65536);
                if ($chunk === false || ($chunk === '' && feof($sock))) {
                    fclose($sock);
                    unset($clients[$id]);

                    continue;
                }
                $clients[$id]['buf'] .= $chunk;
                $clients[$id]['seen'] = microtime(true);
                if (strlen($clients[$id]['buf']) > min($this->maxMessage, self::MAX_MESSAGE) + 3) {
                    $this->say('mensaje demasiado grande; se corta la conexión');
                    fclose($sock);
                    unset($clients[$id]);

                    continue;
                }
                foreach (Mllp::extract($clients[$id]['buf']) as $message) {
                    $ack = ($this->handler)($message, $clients[$id]['peer']);
                    if (! $this->writeAll($sock, Mllp::frame($ack))) {
                        $this->say('el cliente no leyó el ACK a tiempo; se corta la conexión');
                        fclose($sock);
                        unset($clients[$id]);

                        break;
                    }
                }
            }

            // Conexiones mudas por mucho tiempo se cierran.
            $now = microtime(true);
            foreach ($clients as $id => $c) {
                if ($now - $c['seen'] > $this->idleSeconds) {
                    fclose($c['sock']);
                    unset($clients[$id]);
                }
            }
        }

        foreach ($clients as $c) {
            fclose($c['sock']);
        }
        fclose($this->server);
        $this->server = null;
    }

    /**
     * Escribe todo con plazo (sin bloquear el ciclo más de $writeSeconds). Regresa false si no alcanzó.
     *
     * @param  resource  $sock
     */
    private function writeAll($sock, string $data): bool
    {
        $deadline = microtime(true) + max(0.1, $this->writeSeconds);
        $written = 0;
        $total = strlen($data);
        while ($written < $total) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return false;
            }
            $r = $e = null;
            $w = [$sock];
            $ready = @stream_select($r, $w, $e, (int) $left, (int) (($left - (int) $left) * 1e6));
            if ($ready === false) {
                continue; // señal: se revisa el plazo
            }
            if ($ready === 0) {
                return false;
            }
            $n = @fwrite($sock, substr($data, $written));
            if ($n === false) {
                return false;
            }
            $written += $n;
        }

        return true;
    }

    private static function ip(?string $peer): ?string
    {
        if ($peer === null || $peer === '') {
            return null;
        }
        // «1.2.3.4:5678» o «[::1]:5678».
        $pos = strrpos($peer, ':');

        return trim($pos === false ? $peer : substr($peer, 0, $pos), '[]');
    }

    private function say(string $line): void
    {
        if ($this->log) {
            ($this->log)($line);
        }
    }
}
