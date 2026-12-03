<?php

namespace App\Console\Commands;

use App\Domain\Compliance\Sinba\SinbaB002Exporter;
use App\Domain\Compliance\Sinba\SinbaB002Layout;
use App\Models\Study;
use Illuminate\Console\Command;

/**
 * Genera el TXT de Egresos SINBA GIIS-B002-05-09 (primer corte, capa de formato).
 *
 * Por diseño corre en modo --pretend (default): imprime el header de 82 columnas y el resumen de
 * cobertura sin escribir archivo, para verificar el contrato estructural. Con --out escribe el TXT
 * (una línea por estudio; columnas FALTA/PARCIAL vacías hasta que se decida el esquema; las N-A
 * ya se emiten con su valor no-aplica del diccionario — regla del 100% de variables).
 *
 * NO fabrica cumplimiento: reporta explícitamente cuántas columnas emiten dato real vs. vacío.
 */
class SinbaExportB002 extends Command
{
    protected $signature = 'sinba:export-b002
        {--out= : Ruta del TXT a escribir (por defecto solo muestra header + cobertura, no escribe)}
        {--limit=100 : Máximo de estudios a incluir cuando se escribe}';

    protected $description = 'Exporta Egresos SINBA GIIS-B002-05-09 (primer corte de formato; FALTA vacío)';

    public function handle(SinbaB002Exporter $exporter): int
    {
        $this->info("SINBA GIIS-B002-05-09 — ".SinbaB002Layout::count()." columnas");
        $this->line($exporter->header());
        $this->newLine();

        $this->info('Cobertura por estado (matriz M-005):');
        foreach (SinbaB002Layout::coverageSummary() as $status => $n) {
            $this->line(sprintf('  %-10s %d', $status, $n));
        }
        $this->newLine();

        $out = $this->option('out');
        if (! $out) {
            $this->comment('Modo verificación (sin --out): no se escribió archivo.');

            return self::SUCCESS;
        }

        $limit = (int) $this->option('limit');
        $lines = [$exporter->header()];
        Study::with(['patient', 'diagnoses', 'radiologist'])
            ->limit($limit)
            ->each(function (Study $study) use ($exporter, &$lines) {
                $lines[] = $exporter->serializeRow($exporter->mapStudy($study));
            });

        file_put_contents($out, implode("\n", $lines)."\n");
        $this->info(sprintf('Escrito %s (%d líneas de datos).', $out, count($lines) - 1));

        return self::SUCCESS;
    }
}
