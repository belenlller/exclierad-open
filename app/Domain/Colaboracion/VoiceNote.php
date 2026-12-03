<?php

declare(strict_types=1);

namespace App\Domain\Colaboracion;

use Illuminate\Http\UploadedFile;

/**
 * Validación de una nota de voz grabada en el navegador (cédula 64). No se confía en el tipo que manda el
 * navegador: se leen los primeros bytes del archivo y deben ser de un contenedor de audio de MediaRecorder:
 *  - WebM (Chrome, Edge, Firefox): cabecera EBML 1A 45 DF A3 con DocType «webm»;
 *  - Ogg con Opus (Firefox): «OggS» y «OpusHead»;
 *  - MP4 o M4A (Safari): caja «ftyp» en el byte 4.
 * El tamaño y la duración tienen tope (config colaboracion.voice) y la duración declarada debe ser coherente con
 * el tamaño (a lo más 128 kbps de promedio), para que nadie suba un archivo largo diciendo que dura poco.
 */
final class VoiceNote
{
    public const MAX_BITS_PER_SECOND = 128_000;

    /** @return array{mime: string, ext: string}|null */
    public static function sniff(string $head): ?array
    {
        if (strncmp($head, "\x1A\x45\xDF\xA3", 4) === 0 && str_contains(substr($head, 0, 64), 'webm')) {
            return ['mime' => 'audio/webm', 'ext' => 'webm'];
        }
        if (str_starts_with($head, 'OggS') && str_contains(substr($head, 0, 96), 'OpusHead')) {
            return ['mime' => 'audio/ogg', 'ext' => 'ogg'];
        }
        if (strlen($head) >= 12 && substr($head, 4, 4) === 'ftyp') {
            return ['mime' => 'audio/mp4', 'ext' => 'm4a'];
        }

        return null;
    }

    /**
     * Devuelve el tipo detectado o un mensaje de error en español.
     *
     * @return array{mime: string, ext: string}|string
     */
    public static function check(UploadedFile $file, int $durationMs): array|string
    {
        $maxBytes = (int) config('colaboracion.voice.max_bytes', 1_000_000);
        $maxSeconds = (int) config('colaboracion.voice.max_seconds', 120);
        $size = (int) $file->getSize();
        if ($size <= 0 || $size > $maxBytes) {
            return 'La nota de voz pesa más de lo permitido ('.number_format($maxBytes / 1000).' KB).';
        }
        if ($durationMs < 300 || $durationMs > $maxSeconds * 1000) {
            return 'La nota de voz debe durar entre 1 y '.$maxSeconds.' segundos.';
        }
        if ($size > (int) ceil($durationMs / 1000 * self::MAX_BITS_PER_SECOND / 8) + 16_384) {
            return 'El tamaño no corresponde a la duración declarada.';
        }
        $fh = fopen($file->getRealPath(), 'rb');
        $head = $fh ? (string) fread($fh, 128) : '';
        if ($fh) {
            fclose($fh);
        }
        $type = self::sniff($head);

        return $type ?? 'El archivo no es una grabación de audio válida (WebM, Ogg u MP4).';
    }
}
