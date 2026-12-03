<?php

namespace Tests\Feature\Concerns;

/**
 * ZIP armados byte a byte para las pruebas de descompresión: una entrada que declara un tamaño y trae otro
 * (revisión de seguridad 2.0, B1 y P1). Solo ceros: nada de datos.
 */
trait ForgesZips
{
    /**
     * ZIP con entradas de ceros. Cada entrada: [nombre, bytes reales, bytes que declara (null = los reales)].
     *
     * @param  list<array{0: string, 1: int, 2?: ?int}>  $entries
     */
    protected function forgedZip(array $entries): string
    {
        $local = '';
        $central = '';
        foreach ($entries as $e) {
            [$name, $real] = $e;
            $declared = $e[2] ?? $real;
            $raw = str_repeat("\0", $real);
            $data = gzdeflate($raw, 9);
            $crc = crc32($raw);
            $offset = strlen($local);
            $local .= pack('VvvvvvVVVvv', 0x04034B50, 20, 0, 8, 0, 0, $crc, strlen($data), $declared, strlen($name), 0).$name.$data;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014B50, 20, 20, 0, 8, 0, 0, $crc, strlen($data), $declared, strlen($name), 0, 0, 0, 0, 0, $offset).$name;
        }
        $eocd = pack('VvvvvVVv', 0x06054B50, 0, 0, count($entries), count($entries), strlen($central), strlen($local), 0);

        return $local.$central.$eocd;
    }

    /** Bytes de todos los archivos que hay bajo una carpeta (0 si no existe). */
    protected function bytesUnder(string $dir): int
    {
        if (! is_dir($dir)) {
            return 0;
        }
        $total = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $total += $f->getSize();
            }
        }

        return $total;
    }
}
