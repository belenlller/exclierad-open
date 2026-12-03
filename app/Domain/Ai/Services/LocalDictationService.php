<?php

namespace App\Domain\Ai\Services;

use App\Domain\Ai\Exceptions\LocalDictationAudioException;
use App\Domain\Ai\Exceptions\LocalDictationUnavailableException;
use Illuminate\Support\Facades\Http;

/**
 * Dictado 100 % local: el navegador graba por fragmentos (webm/opus o mp4/aac), LocalAudioConverter los
 * pasa a WAV 16 kHz mono con ffmpeg y whisper.cpp (`whisper-server`, servicio su LaunchDaemon de whisper)
 * los transcribe en 127.0.0.1. Al terminar, el texto completo se separa por comandos de voz
 * (DictationVoiceCommands). La voz no sale del servidor, no se usa Google ni Anthropic y NO se cobran
 * créditos de IA.
 *
 * El audio solo vive en el temporal de la subida (PHP lo borra al terminar la petición) y en memoria:
 * whisper-server recibe el WAV en el cuerpo de la petición y no escribe nada en disco. Si el servicio no
 * responde se lanza LocalDictationUnavailableException: el controlador avisa y no cae a la nube.
 */
class LocalDictationService
{
    /** Tope de un fragmento del dictado en vivo (el navegador corta a los 30 s o en una pausa). */
    public const SEGMENT_MAX_SECONDS = 60;

    /** Tope de un dictado subido de una sola vez. */
    public const MAX_SECONDS = 600;

    /**
     * Prompt inicial de Whisper: vocabulario y estilo, NO encabezados con dos puntos (con «Técnica:» al
     * final del prompt Whisper se comía la primera palabra del dictado; medido el 2026-10-23).
     */
    public const DEFAULT_PROMPT = 'Interpretación radiológica dictada por el médico radiólogo en español de México, '
        .'con las secciones técnica, hallazgos e impresión diagnóstica. Resonancia magnética, tomografía computada, '
        .'angiotomografía coronaria, ultrasonido Doppler, mastografía, BI-RADS, TI-RADS, secuencias T1, T2, STIR y '
        .'FLAIR, gadolinio, discopatía, protrusión discal, saco dural, hígado, bazo, vesícula biliar, criterios de Fleischner.';

    public function __construct(
        private readonly LocalAudioConverter $converter,
        private readonly DictationVoiceCommands $commands,
    ) {}

    public static function enabled(): bool
    {
        return config('services.dictation.provider') === 'local';
    }

    /**
     * Transcribe un archivo de audio (un fragmento o un dictado completo). Texto limpio, sin estructurar.
     *
     * @return array{text:string,seconds:float,response_ms:int}
     *
     * @throws LocalDictationUnavailableException
     * @throws LocalDictationAudioException
     */
    public function transcribe(string $path, int $maxSeconds = self::SEGMENT_MAX_SECONDS): array
    {
        $url = $this->endpoint();
        $started = microtime(true);
        $audio = $this->converter->toWav($path, $maxSeconds);

        try {
            $response = Http::timeout((int) config('services.dictation.local.timeout', 50))
                ->acceptJson()
                ->attach('file', $audio['wav'], 'dictado.wav')
                ->post($url, [
                    'language' => 'es',
                    'response_format' => 'json',
                    'temperature' => '0.0',
                    'prompt' => config('services.dictation.local.prompt') ?: self::DEFAULT_PROMPT,
                ]);
        } catch (\Throwable $e) {
            throw new LocalDictationUnavailableException('No se pudo contactar al servicio de dictado local: '.$e->getMessage(), 503, $e);
        }

        $data = $response->json();
        if ($response->serverError() || ! is_array($data)) {
            throw new LocalDictationUnavailableException("El servicio de dictado local respondió {$response->status()}.");
        }
        // 4xx o {"error": …}: whisper-server no pudo leer ese audio; el servicio sí está vivo.
        if ($response->clientError() || isset($data['error']) || ! array_key_exists('text', $data)) {
            throw new LocalDictationAudioException;
        }

        return [
            'text' => $this->commands->clean((string) $data['text']),
            'seconds' => $audio['seconds'],
            'response_ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }

    /** Separa el texto completo del dictado (los fragmentos ya unidos) en Técnica / Hallazgos / Impresión. */
    public function structure(string $text): array
    {
        return $this->commands->structure($this->commands->clean($text));
    }

    /**
     * Endpoint de inferencia. Solo se aceptan hosts de loopback: un .env mal escrito no debe mandar la
     * voz de un dictado fuera del servidor.
     *
     * @throws LocalDictationUnavailableException
     */
    private function endpoint(): string
    {
        $base = rtrim((string) config('services.dictation.local.url'), '/');
        $host = strtolower(trim((string) parse_url($base, PHP_URL_HOST), '[]'));
        $scheme = parse_url($base, PHP_URL_SCHEME);

        if (! in_array($scheme, ['http', 'https'], true) || ! in_array($host, ['127.0.0.1', '::1', 'localhost'], true)) {
            throw new LocalDictationUnavailableException('DICTATION_LOCAL_URL debe apuntar a 127.0.0.1, ::1 o localhost.');
        }

        return $base.'/inference';
    }
}
