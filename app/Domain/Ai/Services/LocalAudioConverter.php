<?php

namespace App\Domain\Ai\Services;

use App\Domain\Ai\Exceptions\LocalDictationAudioException;
use App\Domain\Ai\Exceptions\LocalDictationUnavailableException;
use Illuminate\Support\Facades\Process;

/**
 * Convierte lo que graba el navegador (Chrome: webm/opus, Safari: mp4/aac, Firefox: ogg/opus) al WAV
 * 16 kHz mono que espera whisper.cpp, con el ffmpeg nativo del servidor y SIN archivos intermedios:
 * ffmpeg lee el temporal de la subida (lo borra PHP al terminar la petición) y escribe PCM por stdout.
 *
 * El audio viene del navegador, así que ffmpeg solo acepta los contenedores de audio esperados y el
 * protocolo de archivo: una «grabación» que en realidad sea una lista HLS o un concat no lee otros
 * archivos del servidor ni sale a la red.
 */
class LocalAudioConverter
{
    private const SAMPLE_RATE = 16000;

    private const FORMATS = 'matroska,webm,mov,mp4,m4a,ogg,wav,mp3';

    /**
     * @return array{wav:string,seconds:float}
     *
     * @throws LocalDictationAudioException si el audio no se puede leer o dura más de $maxSeconds
     * @throws LocalDictationUnavailableException si ffmpeg no está instalado o no responde
     */
    public function toWav(string $path, int $maxSeconds): array
    {
        // Un segundo de más para poder distinguir «llegó al tope» de «es más largo».
        $pcm = $this->decode($path, $maxSeconds + 1);

        $seconds = strlen($pcm) / (self::SAMPLE_RATE * 2);
        if ($seconds > $maxSeconds) {
            throw new LocalDictationAudioException("La grabación dura más de {$maxSeconds} segundos.");
        }

        return ['wav' => $this->wavHeader(strlen($pcm)).$pcm, 'seconds' => round($seconds, 2)];
    }

    /**
     * PCM 16 bits, 16 kHz, mono de los primeros $seconds segundos (para revisar si hay voz antes de
     * mandar el audio a la nube). A diferencia de toWav(), una grabación más larga no es error: se corta.
     *
     * @throws LocalDictationAudioException si el audio no se puede leer
     * @throws LocalDictationUnavailableException si ffmpeg no está instalado o no responde
     */
    public function pcm(string $path, int $seconds): string
    {
        return $this->decode($path, $seconds);
    }

    /** ffmpeg → PCM s16le 16 kHz mono por stdout, hasta $seconds segundos. */
    private function decode(string $path, int $seconds): string
    {
        $ffmpeg = (string) config('services.dictation.local.ffmpeg');
        if (! is_executable($ffmpeg)) {
            throw new LocalDictationUnavailableException("ffmpeg no está disponible en {$ffmpeg}.");
        }

        try {
            $result = Process::timeout(30)->run([
                $ffmpeg, '-nostdin', '-hide_banner', '-loglevel', 'error',
                '-protocol_whitelist', 'file,pipe', '-format_whitelist', self::FORMATS,
                '-i', $path,
                '-vn', '-ac', '1', '-ar', (string) self::SAMPLE_RATE, '-t', (string) $seconds,
                '-f', 's16le', 'pipe:1',
            ]);
        } catch (\Throwable $e) {
            throw new LocalDictationUnavailableException('ffmpeg no respondió: '.$e->getMessage(), 503, $e);
        }

        $pcm = $result->output();
        $pcm = substr($pcm, 0, strlen($pcm) - strlen($pcm) % 2); // muestras completas de 16 bits
        if ($result->failed() || $pcm === '') {
            throw new LocalDictationAudioException;
        }

        return $pcm;
    }

    /** Encabezado RIFF/WAVE de 44 bytes para PCM 16 bits, mono, 16 kHz. */
    private function wavHeader(int $bytes): string
    {
        return 'RIFF'.pack('V', 36 + $bytes).'WAVE'
            .'fmt '.pack('VvvVVvv', 16, 1, 1, self::SAMPLE_RATE, self::SAMPLE_RATE * 2, 2, 16)
            .'data'.pack('V', $bytes);
    }
}
