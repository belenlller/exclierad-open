<?php

namespace Tests\Feature\Concerns;

/**
 * Señales sintéticas para las pruebas del dictado: PCM 16 bits, 16 kHz, mono (lo que entrega ffmpeg en
 * LocalAudioConverter). Sin audio real ni archivos en el repo; el ruido sale de un generador fijo.
 */
trait SynthesizesAudio
{
    private int $audioSeed = 12345;

    protected function pcm(array $samples): string
    {
        return pack('s*', ...array_map(fn (float $x) => (int) max(-32768, min(32767, round($x * 32767))), $samples));
    }

    protected function tone(float $hz, float $seconds, float $amp = 0.3): array
    {
        $out = [];
        for ($i = 0; $i < (int) ($seconds * 16000); $i++) {
            $out[] = $amp * sin(2 * M_PI * $hz * $i / 16000);
        }

        return $out;
    }

    protected function silence(float $seconds): array
    {
        return array_fill(0, (int) ($seconds * 16000), 0.0);
    }

    protected function whiteNoise(float $seconds, float $amp = 0.3): array
    {
        $out = [];
        for ($i = 0; $i < (int) ($seconds * 16000); $i++) {
            $this->audioSeed = (1103515245 * $this->audioSeed + 12345) % 2147483648;
            $out[] = $amp * ($this->audioSeed / 1073741824 - 1.0);
        }

        return $out;
    }

    /** Parecido a la voz: vocal (armónicos de un tono grave), consonante fricativa (ruido) y pausa. */
    protected function speechLike(float $seconds): array
    {
        $out = [];
        $pitch = 110.0;
        while (count($out) < $seconds * 16000) {
            for ($i = 0; $i < 0.15 * 16000; $i++) {
                $t = $i / 16000;
                $out[] = 0.25 * sin(2 * M_PI * $pitch * $t) + 0.12 * sin(4 * M_PI * $pitch * $t) + 0.06 * sin(6 * M_PI * $pitch * $t);
            }
            $pitch = $pitch === 110.0 ? 140.0 : 110.0;
            array_push($out, ...$this->whiteNoise(0.07, 0.12), ...$this->silence(0.06));
        }

        return $out;
    }

    /** Pitidos cortos cada segundo, como el micrófono falso de Chrome. */
    protected function beeps(int $count, float $hz = 1000): array
    {
        $out = [];
        for ($s = 0; $s < $count; $s++) {
            array_push($out, ...$this->tone($hz, 0.1), ...$this->silence(0.9));
        }

        return $out;
    }
}
