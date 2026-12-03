<?php

namespace App\Console\Commands\Dicom;

use App\Domain\Pacs\Dimse\DicomScpAssociation;
use App\Domain\Pacs\Mpps\MppsPeerPolicy;
use App\Domain\Pacs\Mpps\MppsProcessor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Receptor DICOM MPPS (N-CREATE / N-SET) y Verification (C-ECHO). DCMTK 3.7 no trae un SCP de MPPS
 * (no existe `ppsscpfs` en la distribución), así que el protocolo lo atiende el propio RIS
 * (App\Domain\Pacs\Dimse) y cada paso mueve el estado del estudio con MppsProcessor. Un proceso hijo por
 * asociación; launchd mantiene vivo al proceso principal (--plist).
 *
 * Revisión de seguridad 2.0 (I4, I5, I10): escucha en DICOM_MPPS_HOST (127.0.0.1 por omisión), solo acepta
 * equipos activos desde su IP (MppsPeerPolicy), con tope de procesos hijos, de tamaño por mensaje y plazo total
 * por asociación.
 */
class MppsScp extends Command
{
    use PrintsLaunchdPlist;

    protected $signature = 'rad:mpps-scp
        {--port= : Puerto DICOM (por omisión dicom.mpps.port)}
        {--host= : Interfaz donde escucha (por omisión DICOM_MPPS_HOST, 127.0.0.1)}
        {--plist : Solo imprime la plantilla de LaunchDaemon}
        {--user=_www : Usuario del LaunchDaemon}
        {--once : Atiende una sola asociación y termina (pruebas)}';

    protected $description = 'Receptor DICOM MPPS: la modalidad avisa inicio, fin o suspensión y el estudio cambia de estado';

    public function handle(): int
    {
        if ($this->option('plist')) {
            $this->line($this->launchdPlist('mpps-scp', 'rad:mpps-scp', (string) $this->option('user')));

            return self::SUCCESS;
        }

        $port = (int) ($this->option('port') ?: config('dicom.mpps.port'));
        $host = (string) ($this->option('host') ?: config('dicom.mpps.host', '127.0.0.1'));
        $server = @stream_socket_server("tcp://{$host}:{$port}", $errno, $errstr);
        if (! $server) {
            $this->error("No se pudo escuchar en {$host}:{$port}: {$errstr}");

            return self::FAILURE;
        }
        $aet = (string) config('dicom.mpps.aet');
        $this->info("MPPS SCP {$aet} escuchando en {$host}:{$port}");
        $fork = function_exists('pcntl_fork') && ! $this->option('once');
        $maxChildren = max(1, (int) config('dicom.mpps.max_children', 10));
        /** @var array<int, true> $children */
        $children = [];

        while (true) {
            if ($fork) {
                while (($done = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
                    unset($children[$done]); // recoge los hijos que ya terminaron
                }
            }
            $conn = @stream_socket_accept($server, 5, $peer);
            if (! $conn) {
                continue;
            }
            if ($fork && count($children) >= $maxChildren) {
                // Tope de procesos (I5): cada asociación es un proceso de hasta memory_limit.
                $this->line(now()->format('Y-m-d H:i:s')." [{$peer}] rechazada: ya hay {$maxChildren} asociaciones abiertas");
                fclose($conn);

                continue;
            }

            if ($fork) {
                $pid = pcntl_fork();
                if ($pid > 0) {
                    $children[$pid] = true;
                    fclose($conn);

                    continue;
                }
                if ($pid === 0) {
                    fclose($server);
                    // El hijo abre su propia conexión a la base: no comparte la del padre.
                    DB::purge();
                    $this->serve($conn, $aet, (string) $peer);
                    exit(0);
                }
            }

            $this->serve($conn, $aet, (string) $peer);
            if ($this->option('once')) {
                return self::SUCCESS;
            }
        }
    }

    private function serve($conn, string $aet, string $peer): void
    {
        $ip = MppsPeerPolicy::ipOf($peer);
        $association = new DicomScpAssociation(
            app(MppsProcessor::class),
            $aet,
            (bool) config('dicom.mpps.strict_called_aet'),
            (int) config('dicom.mpps.timeout', 30),
            fn (string $line) => $this->line(now()->format('Y-m-d H:i:s')." [{$peer}] {$line}"),
            acceptCalling: fn (string $calling) => MppsPeerPolicy::allows($calling, $ip),
            maxMessageBytes: max(1, (int) config('dicom.mpps.max_message_kb', 1024)) * 1024,
            associationSeconds: (int) config('dicom.mpps.association_seconds', 120),
        );
        $association->serve($conn);
        @fclose($conn);
    }
}
