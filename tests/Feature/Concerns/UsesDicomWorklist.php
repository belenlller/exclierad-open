<?php

namespace Tests\Feature\Concerns;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Worklist DICOM encendida sobre una carpeta temporal, con los binarios reales de DCMTK. Sin DCMTK la
 * prueba se salta: lo que se prueba es el archivo que lee wlmscpfs, no una simulación.
 */
trait UsesDicomWorklist
{
    protected string $mwlDir;

    protected function setUpUsesDicomWorklist(): void
    {
        $bin = rtrim((string) config('dicom.dcmtk_bin'), '/');
        if (! is_executable($bin.'/dump2dcm') || ! is_executable($bin.'/dcmdump')) {
            $this->markTestSkipped("DCMTK no está en {$bin}");
        }
        $this->mwlDir = sys_get_temp_dir().'/mwl-test-'.bin2hex(random_bytes(4));
        config([
            'dicom.mwl.enabled' => true,
            'dicom.mwl.dir' => $this->mwlDir,
            'dicom.mwl.aet' => 'TEST_MWL',
            'dicom.mwl.publish_scheduled' => false,
        ]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->mwlDir));
    }

    /** Archivos .wl publicados bajo un AE del servidor MWL. @return list<string> */
    protected function worklistFiles(string $aet = 'TEST_MWL'): array
    {
        return glob("{$this->mwlDir}/{$aet}/*.wl") ?: [];
    }

    /** dcmdump del archivo (con el juego de caracteres convertido a UTF-8). */
    protected function dcmdump(string $path): string
    {
        $bin = rtrim((string) config('dicom.dcmtk_bin'), '/');
        $r = Process::run([$bin.'/dcmdump', '+U8', $path]);
        $this->assertTrue($r->successful(), $r->errorOutput());

        return $r->output();
    }
}
