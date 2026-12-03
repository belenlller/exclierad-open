<?php

declare(strict_types=1);

namespace App\Domain\Pacs\Viewer;

use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

/**
 * Herramientas de DCMTK que usa el visor: xml2dcm (crea el DICOM desde XML), dcmpschk (valida un estado de
 * presentación), dsrdump (valida un documento SR como el KO), dcm2json (lee) e img2dcm/dcmpsprt/dcmprscu
 * (película). Nativo, con el binario de config('viewer.dcmtk_bin'); sin shell, con argumentos en arreglo.
 */
final class Dcmtk
{
    public function bin(string $tool): string
    {
        return rtrim((string) config('viewer.dcmtk_bin'), '/').'/'.$tool;
    }

    public function available(string ...$tools): bool
    {
        foreach ($tools ?: ['xml2dcm'] as $tool) {
            if (! is_executable($this->bin($tool))) {
                return false;
            }
        }

        return true;
    }

    /** @param  list<string>  $args */
    public function run(string $tool, array $args, int $timeout = 60, ?string $cwd = null): ProcessResult
    {
        if (! $this->available($tool)) {
            throw new ViewerObjectException("DCMTK no está instalado ({$tool} en ".config('viewer.dcmtk_bin').').', 503);
        }

        $process = Process::timeout($timeout);
        if ($cwd !== null) {
            $process = $process->path($cwd);
        }

        return $process->run([$this->bin($tool), ...$args]);
    }

    /** Ejecuta y exige éxito; el mensaje de error lleva la salida de DCMTK recortada. */
    public function mustRun(string $tool, array $args, int $timeout = 60, ?string $cwd = null): ProcessResult
    {
        $result = $this->run($tool, $args, $timeout, $cwd);
        if ($result->failed()) {
            throw new ViewerObjectException($tool.' falló: '.mb_substr(trim($result->errorOutput().' '.$result->output()), 0, 400), 422);
        }

        return $result;
    }
}
