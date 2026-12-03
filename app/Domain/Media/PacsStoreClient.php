<?php

namespace App\Domain\Media;

use RuntimeException;

/**
 * Escribe en el PACS por DICOM C-STORE (dcmsend de DCMTK). Es el único camino de escritura de la app hacia el
 * PACS y es independiente del usuario REST de solo lectura de Orthanc: funciona con cualquier PACS que reciba
 * C-STORE. Propone la sintaxis de transferencia de cada archivo (JPEG, video) sin recomprimir.
 */
class PacsStoreClient
{
    public function __construct(private readonly Dcmtk $dcmtk) {}

    public function configured(): bool
    {
        return trim((string) config('medios.store.host')) !== '' && $this->dcmtk->available('dcmsend');
    }

    /** Destino legible para pantallas y bitácora (sin credenciales: DICOM no las lleva). */
    public function target(): string
    {
        return config('medios.store.called_aet').'@'.config('medios.store.host').':'.config('medios.store.port');
    }

    /**
     * Envía los archivos en una sola asociación. Devuelve cuántos aceptó el PACS y los que fallaron.
     *
     * @param  list<string>  $files
     * @return array{sent: int, failed: list<string>, target: string}
     */
    public function send(array $files): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('No hay destino DICOM para escribir en el PACS (PACS_STORE_HOST).');
        }
        if ($files === []) {
            return ['sent' => 0, 'failed' => [], 'target' => $this->target()];
        }

        $report = tempnam(sys_get_temp_dir(), 'dcmsend');
        try {
            $args = [
                '-aet', (string) config('medios.store.calling_aet'),
                '-aec', (string) config('medios.store.called_aet'),
                '-nh', '-to', '20',
                '+crf', $report,
            ];
            $result = $this->dcmtk->run('dcmsend', [...$args, (string) config('medios.store.host'), (string) config('medios.store.port'), ...$files],
                timeout: (int) config('medios.store.timeout', 120) + count($files), mustSucceed: false);

            $statuses = self::parseReport((string) @file_get_contents($report));
            $ok = array_keys(array_filter($statuses, fn ($s) => $s === 'success'));
            $failed = array_values(array_diff($files, $ok));
            if ($ok === [] && ! $result->successful()) {
                throw new RuntimeException('El PACS no recibió los archivos: '.mb_substr(trim($result->errorOutput()), 0, 300));
            }

            return ['sent' => count($ok), 'failed' => $failed, 'target' => $this->target()];
        } finally {
            @unlink($report);
        }
    }

    /**
     * Reporte de dcmsend (+crf): un bloque por archivo con «Filename» y «DIMSE Status». 0x0000 es éxito y
     * 0xB000/0xB007/0xB006 son advertencias que el PACS aceptó.
     *
     * @return array<string, string> ruta → success|failure
     */
    public static function parseReport(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R(?=Number\s+:)/', $text) as $block) {
            if (! preg_match('/^Filename\s+:\s+(.+)$/m', $block, $f)) {
                continue;
            }
            $ok = preg_match('/^DIMSE Status\s+:\s+0x(0000|B000|B006|B007)\b/mi', $block) === 1;
            $out[trim($f[1])] = $ok ? 'success' : 'failure';
        }

        return $out;
    }
}
