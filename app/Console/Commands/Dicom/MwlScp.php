<?php

namespace App\Console\Commands\Dicom;

use App\Domain\Pacs\Worklist\WorklistPublisher;
use App\Models\Branch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Servidor de Modality Worklist: arranca `wlmscpfs` de DCMTK sobre la carpeta que llena
 * WorklistPublisher (una subcarpeta por AE Title del servidor MWL). Pensado para launchd (--plist):
 * el proceso de PHP se reemplaza por wlmscpfs, así launchd vigila al servidor mismo.
 */
class MwlScp extends Command
{
    use PrintsLaunchdPlist;

    protected $signature = 'rad:mwl-scp
        {--port= : Puerto DICOM (por omisión dicom.mwl.port)}
        {--plist : Solo imprime la plantilla de LaunchDaemon}
        {--user=_www : Usuario del LaunchDaemon (el mismo que escribe la worklist)}
        {--check : Solo prepara las carpetas y muestra el comando, sin arrancar}
        {--pf : Solo imprime las reglas de pf que dejan pasar a la worklist y al MPPS solo las IP de los equipos}';

    protected $description = 'Servidor DICOM Modality Worklist (wlmscpfs de DCMTK) con la worklist que escribe el RIS';

    public function handle(): int
    {
        if ($this->option('plist')) {
            $this->line($this->launchdPlist('mwl-scp', 'rad:mwl-scp', (string) $this->option('user')));

            return self::SUCCESS;
        }
        if ($this->option('pf')) {
            return $this->printPf();
        }

        $bin = rtrim((string) config('dicom.dcmtk_bin'), '/').'/wlmscpfs';
        if (! is_executable($bin)) {
            $this->error("No se encontró wlmscpfs en {$bin} (DCMTK_BIN).");

            return self::FAILURE;
        }

        $dir = rtrim((string) config('dicom.mwl.dir'), '/');
        $aets = Branch::whereNotNull('dicom_aet')->where('dicom_aet', '!=', '')->pluck('dicom_aet')
            ->push((string) config('dicom.mwl.aet'))
            ->map(fn ($a) => WorklistPublisher::aet((string) $a))->filter()->unique();
        foreach ($aets as $aet) {
            File::ensureDirectoryExists("{$dir}/{$aet}", 0775);
            if (! is_file("{$dir}/{$aet}/lockfile")) {
                touch("{$dir}/{$aet}/lockfile");
            }
        }

        $port = (int) ($this->option('port') ?: config('dicom.mwl.port'));
        // -dfp: raíz de la base; cada AE llamado es una subcarpeta. Rechaza archivos incompletos (+dfr, por omisión).
        // --max-associations: tope de procesos (revisión de seguridad 2.0, I10).
        $args = ['--max-associations', (string) max(1, (int) config('dicom.mwl.max_associations', 10)), '-dfp', $dir, (string) $port];
        $this->info("wlmscpfs {$port} sobre {$dir} (AE: ".$aets->implode(', ').')');
        // wlmscpfs escucha en todas las interfaces y contesta nombre, ID y fecha de nacimiento a cualquier AE que
        // conozca el del servidor: sin pf que solo deje pasar a las modalidades, la worklist queda expuesta.
        $this->warn('wlmscpfs escucha en todas las interfaces: instala las reglas de pf de `rad:mwl-scp --pf` (docs/DICOM_MWL_MPPS.md).');
        if ($this->option('check')) {
            $this->line($bin.' '.implode(' ', $args));

            return self::SUCCESS;
        }

        if (! function_exists('pcntl_exec')) {
            passthru(escapeshellarg($bin).' '.implode(' ', array_map('escapeshellarg', $args)), $code);

            return (int) $code;
        }
        pcntl_exec($bin, $args);
        $this->error('No se pudo arrancar wlmscpfs.');

        return self::FAILURE;
    }

    /**
     * Reglas de pf (ancla) para los puertos de worklist y MPPS: solo pasan las IP de los equipos activos con AE
     * Title. Requisito de instalación (revisión de seguridad 2.0, I10): el servidor puede tener IP pública.
     */
    private function printPf(): int
    {
        $ips = \App\Models\Equipment::query()->active()->whereNotNull('ae_title')->where('ae_title', '!=', '')
            ->pluck('ip_address')->map(fn ($ip) => trim((string) $ip))->filter()->unique()->values();
        $ports = (int) config('dicom.mwl.port').', '.(int) config('dicom.mpps.port');
        $this->line('# Ancla de pf para la worklist y el MPPS (docs/DICOM_MWL_MPPS.md). Generada por rad:mwl-scp --pf.');
        if ($ips->isEmpty()) {
            $this->line('# Ningún equipo activo tiene IP: sin ellas no pasa nadie. Captúralas en Equipos y vuelve a generar.');
        }
        $this->line('table <modalidades> persist { '.$ips->implode(', ').' }');
        $this->line("block in quick proto tcp from ! <modalidades> to any port { {$ports} }");
        $this->line("pass in quick proto tcp from <modalidades> to any port { {$ports} } keep state");

        return self::SUCCESS;
    }
}
