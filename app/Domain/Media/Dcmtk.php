<?php

namespace App\Domain\Media;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Corre las herramientas de DCMTK (nativas, Homebrew) con argumentos en arreglo: nada pasa por un shell,
 * así que un nombre de paciente o de archivo no puede inyectar comandos.
 */
class Dcmtk
{
    public function bin(string $tool): string
    {
        if (! preg_match('/^[a-z0-9]+$/', $tool)) {
            throw new RuntimeException('Herramienta DCMTK inválida.');
        }

        return rtrim((string) config('medios.dcmtk_bin'), '/').'/'.$tool;
    }

    public function available(string ...$tools): bool
    {
        foreach ($tools as $tool) {
            if (! is_executable($this->bin($tool))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Corre la herramienta y devuelve el resultado; con $mustSucceed lanza si sale distinto de 0.
     *
     * @param  list<string>  $args
     */
    public function run(string $tool, array $args, ?string $cwd = null, int $timeout = 300, bool $mustSucceed = true): ProcessResult
    {
        $pending = Process::timeout($timeout);
        if ($cwd !== null) {
            $pending = $pending->path($cwd);
        }
        $result = $pending->run([$this->bin($tool), ...$args]);
        if ($mustSucceed && ! $result->successful()) {
            throw new RuntimeException($tool.' falló ('.$result->exitCode().'): '.mb_substr(trim($result->errorOutput() ?: $result->output()), 0, 500));
        }

        return $result;
    }

    /**
     * Etiquetas de uno o varios archivos con dcmdump (UIDs en número, sin nombres simbólicos).
     * Devuelve [ruta => [ 'GGGG,EEEE' => valor ]]. Un archivo que no es DICOM queda sin la etiqueta
     * 0002,0010 (sintaxis de transferencia): pídela siempre para distinguirlo.
     *
     * @param  list<string>  $files
     * @param  list<string>  $tags  p. ej. ['0010,0020', '0020,000D']
     * @return array<string, array<string, string>>
     */
    public function tags(array $files, array $tags): array
    {
        $out = [];
        foreach (array_chunk($files, 200) as $chunk) {
            $args = ['-q', '+F', '-Un', '-M'];
            foreach ($tags as $t) {
                $args[] = '+P';
                $args[] = $t;
            }
            $result = $this->run('dcmdump', [...$args, ...$chunk], mustSucceed: false);
            $current = null;
            foreach (preg_split('/\R/', $result->output()) as $line) {
                if (preg_match('/^# dcmdump \(\d+\/\d+\): (.+)$/', $line, $m)) {
                    $current = $m[1];
                    $out[$current] ??= [];

                    continue;
                }
                if ($current !== null && preg_match('/^\s*\(([0-9a-fA-F]{4}),([0-9a-fA-F]{4})\) [A-Z]{2} (.*?)\s+#\s*\d+,/', $line, $m)) {
                    $key = strtoupper($m[1].','.$m[2]);
                    $out[$current][$key] ??= self::value($m[3]);
                }
            }
        }

        return $out;
    }

    /** «[ABC]» → «ABC», «=1.2.3» → «1.2.3», «(no value available)» → «». */
    private static function value(string $raw): string
    {
        $raw = trim($raw);
        if (str_starts_with($raw, '[')) {
            return rtrim(substr($raw, 1, (int) strrpos($raw, ']') - 1));
        }
        if (str_starts_with($raw, '=')) {
            return substr($raw, 1);
        }

        return str_starts_with($raw, '(') ? '' : $raw;
    }
}
