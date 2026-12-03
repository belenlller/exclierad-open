<?php

declare(strict_types=1);

namespace App\Domain\Pacs\Viewer;

/**
 * Impresión en película (DICOM Basic Grayscale Print Management) con DCMTK:
 *  1. cada imagen elegida en el visor (JPEG con sus anotaciones) se vuelve una Captura Secundaria en escala de
 *     grises (GD de PHP y `xml2dcm`);
 *  2. `dcmpsprt` arma la sesión de película (formato STANDARD\columnas,filas, tamaño, copias y medio) como
 *     Stored Print y Hardcopy Grayscale;
 *  3. `dcmprscu` la envía a la impresora DICOM configurada (`viewer.print`) y se lee su respuesta.
 * Cada trabajo usa su propia carpeta con un `dcmpstat.cfg` generado; nada queda en la configuración de DCMTK.
 */
final class FilmPrinter
{
    public function __construct(private readonly Dcmtk $dcmtk, private readonly SecondaryCaptureWriter $captures) {}

    public static function configured(): bool
    {
        return (string) config('viewer.print.ae_title') !== '' && (string) config('viewer.print.host') !== '' && (int) config('viewer.print.port') > 0;
    }

    /**
     * @param  array<string, string|null>  $study
     * @param  list<string>  $jpegs  bytes JPEG o PNG de cada cuadro, en orden
     * @return array{images: int, layout: string, film_size: string, printer: string, log: string}
     */
    public function print(array $study, array $jpegs, int $rows, int $cols, string $filmSize, int $copies, string $workDir): array
    {
        if (! self::configured()) {
            throw new ViewerObjectException('No hay impresora DICOM configurada (DICOM_PRINTER_AE, DICOM_PRINTER_HOST y DICOM_PRINTER_PORT). La película se puede descargar como imagen.', 503);
        }
        if (! in_array($filmSize, (array) config('viewer.print.film_sizes'), true)) {
            throw new ViewerObjectException('Tamaño de película no permitido.', 422);
        }
        foreach (['db', 'spool', 'log'] as $d) {
            @mkdir($workDir.'/'.$d, 0750, true);
        }
        $cfg = $workDir.'/dcmpstat.cfg';
        file_put_contents($cfg, $this->config($rows, $cols));

        $series = DicomUid::make();
        $files = [];
        foreach (array_values($jpegs) as $i => $bytes) {
            $files[] = $this->captures->write($study, $bytes, $series, $i + 1, $workDir, 'PELICULA', 9003);
        }

        $this->dcmtk->mustRun('dcmpsprt', [
            '-c', $cfg, '-p', 'IMPRESORA', '-l', (string) $cols, (string) $rows,
            '--filmsize', $filmSize,
            ...$files,
        ], 120, $workDir);
        $sp = glob($workDir.'/db/SP_*.dcm') ?: [];
        if ($sp === []) {
            throw new ViewerObjectException('dcmpsprt no generó la sesión de película.', 422);
        }

        // Copias, medio y etiqueta van en la sesión que manda dcmprscu (dcmpsprt solo los acepta al encolar).
        $send = $this->dcmtk->run('dcmprscu', [
            '-v', '-c', $cfg, '-p', 'IMPRESORA',
            '--copies', (string) max(1, min(5, $copies)), '--medium-type', (string) config('viewer.print.medium'), '--label', 'VISOR',
            $sp[0],
        ], 120, $workDir);
        $log = trim($send->output()."\n".$send->errorOutput());
        if ($send->failed() || ! str_contains($log, 'Association accepted') || preg_match('/^(E|F): /m', $log)) {
            throw new ViewerObjectException('La impresora DICOM no aceptó la película: '.mb_substr($log, -400), 502);
        }

        return [
            'images' => count($files),
            'layout' => $rows.'x'.$cols,
            'film_size' => $filmSize,
            'printer' => (string) config('viewer.print.ae_title'),
            'log' => 'dcmprscu: Association accepted, sin errores',
        ];
    }

    private function config(int $rows, int $cols): string
    {
        $p = (array) config('viewer.print');
        $bin = rtrim((string) config('viewer.dcmtk_bin'), '/');
        $ae = preg_replace('/[^A-Z0-9_ -]/', '', strtoupper((string) $p['ae_title']));
        $calling = preg_replace('/[^A-Z0-9_ -]/', '', strtoupper((string) $p['calling_ae']));
        $host = preg_replace('/[^A-Za-z0-9.:-]/', '', (string) $p['host']);
        $sizes = implode('\\', (array) $p['film_sizes']);
        $medium = preg_replace('/[^A-Z0-9 _]/', '', strtoupper((string) $p['medium']));

        return <<<CFG
        [[GENERAL]]
        [APPLICATION]
        LogDirectory = log
        LogLevel = INFO
        [PRINT]
        Spooler = {$bin}/dcmprscu
        Server = {$bin}/dcmprscp
        Directory = spool
        DetailedLog = false
        BinaryLog = false
        Sleep = 1
        MinPrintResolution = 256\\256
        MaxPrintResolution = 8192\\8192
        DefaultIllumination = 2000
        DefaultReflection = 10
        DeletePrintJobs = true
        AlwaysDeleteTerminateJobs = true
        [DATABASE]
        Directory = db
        [NETWORK]
        aetitle = {$calling}
        [[COMMUNICATION]]
        [IMPRESORA]
        Aetitle = {$ae}
        Description = Impresora DICOM del visor
        Hostname = {$host}
        Port = {$p['port']}
        Type = REMOTEPRINTER
        DisplayFormat = {$cols},{$rows}
        FilmSizeID = {$sizes}
        MediumType = {$medium}
        MaxPDU = 32768
        ImplicitOnly = false
        DisableNewVRs = false
        Supports12Bit = false
        SupportsPresentationLUT = false
        PresentationLUTinFilmSession = false
        PresentationLUTMatchRequired = false

        CFG;
    }
}
