<?php

namespace App\Domain\Ai\Services;

/**
 * ¿Hay voz en la grabación? Revisión barata, en el servidor y sin red, ANTES de mandar el audio del
 * dictado a la nube: el modelo de audio, ante un tono o ruido, puede devolver un texto inventado.
 *
 * Mide cuadros de 20 ms sobre PCM 16 bits, 16 kHz, mono:
 *  - Sonido: al menos MIN_ACTIVE_SECONDS de cuadros por encima del piso (descarta el silencio).
 *  - Variación de cruces por cero entre cuadros con sonido: la voz alterna vocales (pocos cruces) y
 *    consonantes como s, f o ch (muchos); un tono, unos pitidos, un barrido o un ruido estable no.
 *
 * Calibración (2026-11-20, voces es_MX de macOS en webm/opus y m4a, con eco, banda telefónica, volumen
 * bajo y ruido blanco, rosa, café o zumbido de 60 Hz): la voz dio zcr_cv ≥ 0.52 y dzcr ≥ 0.25; tonos de
 * 440 Hz y 1 kHz, pitidos de 1 s, barrido, tono modulado y ruidos dieron zcr_cv ≤ 0.26 o dzcr ≤ 0.13
 * (el barrido, dzcr 0.008). Los umbrales quedan del lado de dejar pasar: lo que pase sigue revisado
 * por la transcripción y la validación de la salida (DictationGrounding).
 */
final class SpeechPresence
{
    /** Basta el principio de la grabación para saber si alguien está dictando. */
    public const MAX_SECONDS = 120;

    public const MIN_ACTIVE_SECONDS = 0.3;

    public const MIN_ZCR_CV = 0.35;

    public const MIN_ZCR_DELTA = 0.15;

    private const SAMPLE_RATE = 16000;

    private const FRAME = 320; // 20 ms

    /** Piso absoluto (≈ −50 dBFS) y relativo al percentil 95 de la energía. */
    private const ABS_FLOOR = 0.003;

    private const REL_FLOOR = 0.1;

    /**
     * @return array{speech:bool,seconds:float,active_seconds:float,zcr_cv:float,zcr_delta:float}
     */
    public function analyze(string $pcm): array
    {
        $samples = intdiv(strlen($pcm), 2);
        $rms = [];
        $zcr = [];
        for ($offset = 0; $offset + self::FRAME <= $samples; $offset += self::FRAME) {
            $frame = unpack('s*', substr($pcm, $offset * 2, self::FRAME * 2));
            $energy = 0.0;
            $crossings = 0;
            $previous = null;
            foreach ($frame as $value) {
                $energy += $value * $value;
                if ($previous !== null && ($value >= 0) !== ($previous >= 0)) {
                    $crossings++;
                }
                $previous = $value;
            }
            $rms[] = sqrt($energy / self::FRAME) / 32768;
            $zcr[] = $crossings / self::FRAME;
        }

        $result = ['speech' => false, 'seconds' => round($samples / self::SAMPLE_RATE, 2), 'active_seconds' => 0.0, 'zcr_cv' => 0.0, 'zcr_delta' => 0.0];
        if ($rms === []) {
            return $result;
        }

        $sorted = $rms;
        sort($sorted);
        $p95 = $sorted[(int) floor(0.95 * (count($sorted) - 1))];
        $floor = max(self::ABS_FLOOR, self::REL_FLOOR * $p95);

        $active = [];
        foreach ($rms as $i => $value) {
            if ($value >= $floor) {
                $active[] = $zcr[$i];
            }
        }

        $result['active_seconds'] = round(count($active) * self::FRAME / self::SAMPLE_RATE, 2);
        if (count($active) < 2) {
            return $result;
        }

        $mean = array_sum($active) / count($active);
        if ($mean <= 0.0) {
            return $result;
        }
        $variance = 0.0;
        $delta = 0.0;
        foreach ($active as $i => $value) {
            $variance += ($value - $mean) ** 2;
            if ($i > 0) {
                $delta += abs($value - $active[$i - 1]);
            }
        }
        $result['zcr_cv'] = round(sqrt($variance / count($active)) / $mean, 3);
        $result['zcr_delta'] = round(($delta / (count($active) - 1)) / $mean, 3);

        $result['speech'] = $result['active_seconds'] >= self::MIN_ACTIVE_SECONDS
            && $result['zcr_cv'] >= self::MIN_ZCR_CV
            && $result['zcr_delta'] >= self::MIN_ZCR_DELTA;

        return $result;
    }
}
