<?php

namespace App\Console\Commands\Informes;

use App\Models\ReportCode;
use Illuminate\Console\Command;

/**
 * Carga un catálogo de códigos para el reporte desde un CSV del cliente (cédula 142): el de códigos
 * ACR, cuya licencia impide incluirlo en el sistema, u otro sistema propio. Columnas: código,
 * descripción. Idempotente: actualiza por (sistema, código); no borra lo que ya existe.
 */
class CargarCodigos extends Command
{
    protected $signature = 'informes:cargar-codigos {system : ACR, BIRADS u otro designador en mayúsculas} {file : CSV con código y descripción}';

    protected $description = 'Carga o actualiza un catálogo de códigos del reporte desde un CSV';

    public function handle(): int
    {
        $system = strtoupper((string) $this->argument('system'));
        if (! preg_match('/^[A-Z0-9_]{2,20}$/', $system)) {
            $this->error('El sistema usa de 2 a 20 mayúsculas, números o guion bajo.');

            return self::FAILURE;
        }
        $file = (string) $this->argument('file');
        if (! is_readable($file)) {
            $this->error("No se puede leer {$file}.");

            return self::FAILURE;
        }
        $fh = fopen($file, 'r');
        $n = 0;
        $skipped = 0;
        while (($row = fgetcsv($fh)) !== false) {
            $code = trim((string) ($row[0] ?? ''));
            $desc = trim((string) ($row[1] ?? ''));
            $code = preg_replace('/^\x{FEFF}/u', '', $code);
            if ($code === '' || $desc === '' || mb_strlen($code) > 50 || in_array(mb_strtolower($code), ['codigo', 'código', 'code'], true)) {
                $skipped++;

                continue;
            }
            ReportCode::updateOrCreate(['system' => $system, 'code' => $code],
                ['description' => mb_substr($desc, 0, 500), 'source' => basename($file), 'active' => true]);
            $n++;
        }
        fclose($fh);
        $this->info("{$system}: {$n} códigos cargados o actualizados; {$skipped} renglones omitidos.");

        return self::SUCCESS;
    }
}
