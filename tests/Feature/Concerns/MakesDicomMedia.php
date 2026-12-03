<?php

namespace Tests\Feature\Concerns;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Archivos DICOM REALES para las pruebas de medios, hechos con DCMTK (dump2dcm, img2dcm, dcmmkdir), y un PACS
 * de prueba: storescp de DCMTK escuchando en un puerto alto. Todo ficticio. Si DCMTK no está instalado, la
 * prueba se salta (no se simula).
 */
trait MakesDicomMedia
{
    protected string $dicomTmp;

    /** @var list<Process> */
    private array $scpProcesses = [];

    protected function setUpDicomMedia(): void
    {
        $bin = '/opt/homebrew/bin';
        foreach (['dump2dcm', 'img2dcm', 'dcmmkdir', 'dcmdump', 'dcm2img', 'dcmsend', 'storescp', 'dcmodify'] as $tool) {
            if (! is_executable("{$bin}/{$tool}")) {
                $this->markTestSkipped("Falta DCMTK ({$tool}) en {$bin}.");
            }
        }
        config(['medios.dcmtk_bin' => $bin]);
        // En la carpeta temporal del sistema: la ruta del repo lleva espacios y el formato de dump2dcm no los admite.
        $this->dicomTmp = rtrim(sys_get_temp_dir(), '/').'/exclierad-medios-'.Str::random(8);
        File::ensureDirectoryExists($this->dicomTmp);
        $this->beforeApplicationDestroyed(function () {
            foreach ($this->scpProcesses as $p) {
                $p->stop(1);
            }
            File::deleteDirectory($this->dicomTmp);
        });
    }

    /**
     * Corte de TC ficticio, 16 bits sin compresión, con ventana en el archivo.
     *
     * @param  array{patient_id: string, name: string, study: string, series: string, sop?: string, series_number?: int, instance?: int, date?: string, rows?: int, modality?: string, description?: string}  $o
     */
    protected function makeCtSlice(string $path, array $o): string
    {
        $rows = $o['rows'] ?? 128;
        $raw = $path.'.raw';
        $pixels = '';
        for ($y = 0; $y < $rows; $y++) {
            for ($x = 0; $x < $rows; $x++) {
                // Círculo «hueso» sobre fondo «agua»: valores de 0 a 2000.
                $d = hypot($x - $rows / 2, $y - $rows / 2);
                $pixels .= pack('v', $d < $rows / 4 ? 2000 : (int) (1000 + 200 * sin($x / 7)));
            }
        }
        file_put_contents($raw, $pixels);
        $sop = $o['sop'] ?? '2.25.'.random_int(1000000, 9999999).random_int(1000000, 9999999);
        $dump = [
            '(0002,0010) UI [1.2.840.10008.1.2.1]',
            '(0008,0016) UI [1.2.840.10008.5.1.4.1.1.2]',
            '(0008,0018) UI ['.$sop.']',
            '(0008,0020) DA ['.($o['date'] ?? '20260310').']',
            '(0008,0060) CS ['.($o['modality'] ?? 'CT').']',
            '(0008,1030) LO ['.($o['description'] ?? 'TC DE PRUEBA').']',
            '(0008,103e) LO [SERIE '.($o['series_number'] ?? 1).']',
            '(0010,0010) PN ['.$o['name'].']',
            '(0010,0020) LO ['.$o['patient_id'].']',
            '(0010,0030) DA [19850412]',
            '(0010,0040) CS [F]',
            '(0020,000d) UI ['.$o['study'].']',
            '(0020,000e) UI ['.$o['series'].']',
            '(0020,0011) IS ['.($o['series_number'] ?? 1).']',
            '(0020,0013) IS ['.($o['instance'] ?? 1).']',
            '(0028,0002) US 1',
            '(0028,0004) CS [MONOCHROME2]',
            '(0028,0010) US '.$rows,
            '(0028,0011) US '.$rows,
            '(0028,0030) DS [0.5\\0.5]',
            '(0028,0100) US 16',
            '(0028,0101) US 16',
            '(0028,0102) US 15',
            '(0028,0103) US 0',
            '(0028,1050) DS [1200]',
            '(0028,1051) DS [1600]',
            '(7fe0,0010) OW ='.$raw,
        ];
        file_put_contents($path.'.dump', implode("\n", $dump)."\n");
        $this->dcmtk(['dump2dcm', '+te', $path.'.dump', $path]);
        @unlink($raw);
        @unlink($path.'.dump');

        return $sop;
    }

    /** Foto clínica JPEG encapsulada como Secondary Capture (JPEG Baseline, sin recomprimir). */
    protected function makeJpegInstance(string $path, array $o): void
    {
        $jpg = $path.'.jpg';
        $this->makeJpeg($jpg, 320, 240);
        $this->dcmtk(['img2dcm', '-i', 'JPEG', '-k', '0010,0010='.$o['name'], '-k', '0010,0020='.$o['patient_id'],
            '-k', '0020,000D='.$o['study'], '-k', '0020,000E='.$o['series'], '-k', '0020,0011='.($o['series_number'] ?? 9),
            '-k', '0020,0013=1', '-k', '0008,0060=OT', '-k', '0008,0020='.($o['date'] ?? '20260310'), $jpg, $path]);
        @unlink($jpg);
    }

    protected function makeJpeg(string $path, int $w, int $h): void
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, 30, 60, 90));
        imagefilledellipse($im, (int) ($w / 2), (int) ($h / 2), (int) ($w / 2), (int) ($h / 2), imagecolorallocate($im, 220, 200, 180));
        imagejpeg($im, $path, 90);
    }

    protected function makePng(string $path, int $w, int $h): void
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, 200, 220, 240));
        imagepng($im, $path);
    }

    /** PDF mínimo válido (una página en blanco). */
    protected function makePdf(string $path): void
    {
        file_put_contents($path, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj 3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 612 792]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
    }

    /** ZIP con los archivos dados (nombre dentro del ZIP => ruta). */
    protected function zipOf(array $files): string
    {
        $zipPath = $this->dicomTmp.'/'.Str::random(6).'.zip';
        $zip = new \ZipArchive;
        $zip->open($zipPath, \ZipArchive::CREATE);
        foreach ($files as $name => $path) {
            $zip->addFile($path, $name);
        }
        $zip->close();

        return $zipPath;
    }

    /** Etiqueta de un archivo con dcmdump (valor sin corchetes). */
    protected function dicomTag(string $file, string $tagPath): string
    {
        $out = $this->dcmtk(['dcmdump', '-q', '-Un', '-M', '+P', $tagPath, $file], false);
        // Con una ruta de secuencia dcmdump imprime la secuencia entera: se busca la línea de la última etiqueta.
        $last = strtolower(substr($tagPath, (int) strrpos('.'.$tagPath, '.')));

        // Texto entre corchetes; los números (US, UL) van sin corchetes.
        return preg_match('/^\s*\('.preg_quote($last, '/').'\) [A-Z]{2} (?:\[(.*?)\]|(\d\S*))/mi', $out, $m) ? ($m[1] !== '' ? $m[1] : ($m[2] ?? '')) : '';
    }

    /** PACS de prueba: storescp en un puerto alto libre. Devuelve [puerto, carpeta de lo recibido]. */
    protected function startStoreScp(string $aet = 'PACSPRUEBA'): array
    {
        $dir = $this->dicomTmp.'/recibido-'.Str::random(4);
        File::ensureDirectoryExists($dir);
        for ($try = 0; $try < 10; $try++) {
            $port = random_int(20000, 45000);
            $probe = @stream_socket_server("tcp://127.0.0.1:{$port}");
            if ($probe === false) {
                continue;
            }
            fclose($probe);
            $p = new Process(['/opt/homebrew/bin/storescp', '-aet', $aet, '+xa', '-od', $dir, (string) $port]);
            $p->start();
            $this->scpProcesses[] = $p;
            for ($i = 0; $i < 50; $i++) {
                $s = @fsockopen('127.0.0.1', $port, $e, $es, 0.1);
                if ($s) {
                    fclose($s);
                    config(['medios.store' => ['host' => '127.0.0.1', 'port' => $port, 'called_aet' => $aet, 'calling_aet' => 'EXCLIERADPRUEBA', 'timeout' => 30]]);

                    return [$port, $dir];
                }
                usleep(100000);
            }
        }
        $this->fail('No arrancó storescp.');
    }

    /** @return list<string> */
    protected function received(string $dir): array
    {
        return array_values(array_map(fn ($f) => $f->getPathname(), File::files($dir)));
    }

    protected function dcmtk(array $cmd, bool $mustSucceed = true): string
    {
        $cmd[0] = '/opt/homebrew/bin/'.$cmd[0];
        $p = new Process($cmd);
        $p->run();
        if ($mustSucceed && ! $p->isSuccessful()) {
            $this->fail('DCMTK falló: '.implode(' ', array_slice($cmd, 0, 2)).' '.$p->getErrorOutput());
        }

        return $p->getOutput();
    }
}
