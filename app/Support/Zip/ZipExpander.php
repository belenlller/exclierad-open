<?php

namespace App\Support\Zip;

use App\Support\DiskSpace;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Saca las entradas de un ZIP a nombres que decide quien llama (los nombres del ZIP nunca se usan como ruta:
 * sin zip-slip) y cuenta cada byte que de verdad se escribe contra un ByteBudget. El tamaño que declara el ZIP
 * (`statIndex()['size']`) no se usa para nada: se puede forjar.
 *
 * Si algo se pasa (bytes, número de entradas o la reserva de disco), se borra todo lo escrito en esta llamada y
 * se lanza ZipLimitExceeded.
 */
final class ZipExpander
{
    private const CHUNK = 1048576;

    /** Cada cuántos bytes escritos se vuelve a revisar el espacio libre. */
    private const DISK_CHECK_EVERY = 64 * 1048576;

    /**
     * @param  callable(int, string): ?string  $destFor  ruta de destino de la entrada ($index, $name), o null para saltarla
     * @param  ?string  $diskDir  carpeta cuyo disco se vigila (reserva de DiskSpace); null = no se vigila
     * @return list<array{index: int, name: string, path: string, bytes: int}>
     *
     * @throws ZipLimitExceeded
     */
    public static function expand(ZipArchive $zip, ByteBudget $budget, int $maxEntries, callable $destFor, ?string $diskDir = null): array
    {
        $written = [];
        $sinceCheck = 0;
        try {
            if ($diskDir !== null) {
                DiskSpace::ensure($diskDir);
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if ($name === '' || str_ends_with($name, '/')) {
                    continue;
                }
                $dest = $destFor($i, $name);
                if ($dest === null) {
                    continue;
                }
                if (count($written) >= $maxEntries) {
                    throw new ZipLimitExceeded('El ZIP trae demasiados archivos.');
                }
                $stream = $zip->getStreamIndex($i);
                if ($stream === false) {
                    continue;
                }
                $out = @fopen($dest, 'wb');
                if ($out === false) {
                    fclose($stream);
                    throw new RuntimeException('No se pudo escribir un archivo del ZIP.');
                }
                $slot = count($written);
                $written[] = ['index' => $i, 'name' => $name, 'path' => $dest, 'bytes' => 0];
                try {
                    while (! feof($stream)) {
                        $buf = fread($stream, self::CHUNK);
                        if ($buf === false || $buf === '') {
                            break;
                        }
                        $n = strlen($buf);
                        // Se cobra ANTES de escribir: nada pasa del presupuesto.
                        $budget->consume($n);
                        $sinceCheck += $n;
                        if ($diskDir !== null && $sinceCheck >= self::DISK_CHECK_EVERY) {
                            DiskSpace::ensure($diskDir);
                            $sinceCheck = 0;
                        }
                        if (fwrite($out, $buf) !== $n) {
                            throw new RuntimeException('No se pudo escribir un archivo del ZIP (¿disco lleno?).');
                        }
                        $written[$slot]['bytes'] += $n;
                    }
                } finally {
                    fclose($out);
                    fclose($stream);
                }
            }
        } catch (Throwable $e) {
            foreach ($written as $w) {
                @unlink($w['path']);
            }
            throw $e;
        }

        return $written;
    }
}
