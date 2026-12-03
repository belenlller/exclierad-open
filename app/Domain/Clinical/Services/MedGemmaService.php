<?php

namespace App\Domain\Clinical\Services;

use App\Domain\Ai\Enums\AiFeature;
use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Services\AiCreditService;
use App\Domain\Ai\Services\GoogleCloudToken;
use App\Models\AiModel;
use App\Models\StudyImage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Apoyo IA radiológico con MedGemma 1.5 (Vertex AI, endpoint dedicado del proyecto de Google Cloud configurado). Toma los PNG
 * derivados de un estudio DICOM y genera un BORRADOR de interpretación que el médico revisa y firma
 * (NO es diagnóstico definitivo). Cobra créditos del monedero. El token de Vertex lo da
 * GoogleCloudToken (llave de cuenta de servicio en el servidor, metadata server en Cloud Run).
 *
 * Los mensajes MSG_* son los únicos que la pantalla puede mostrar: cualquier otro error (token,
 * permisos, endpoint) lleva detalles internos y se queda en el log.
 */
class MedGemmaService
{
    private const MAX_IMAGES = 8;

    /** Mensaje llano para el médico cuando el modelo no se puede usar (configuración, permisos, red). */
    public const MSG_UNAVAILABLE = 'El Apoyo IA no está disponible en este momento. Puedes escribir la interpretación '
        .'sin él; si el problema sigue, avisa a sistemas.';

    public const MSG_STILL_WAKING = 'El Apoyo IA tardó demasiado en encender. Vuelve a intentarlo en unos minutos.';

    public const MSG_NO_IMAGES = 'No hay imágenes derivadas para analizar.';

    /** Errores que sí se le dicen al médico tal cual; el resto se resume en MSG_UNAVAILABLE. */
    public const PUBLIC_MESSAGES = [self::MSG_UNAVAILABLE, self::MSG_STILL_WAKING, self::MSG_NO_IMAGES];

    public function __construct(private readonly AiCreditService $credits) {}

    /** Lo que la pantalla puede mostrar de un error: el mensaje si es público, si no el genérico. */
    public static function publicMessage(?string $message): string
    {
        return in_array($message, self::PUBLIC_MESSAGES, true) ? $message : self::MSG_UNAVAILABLE;
    }

    /**
     * @return array{report:string,balance:float,log_id:int}
     */
    public function generateReport(StudyImage $image, string $studyName, ?string $clinicalInfo = null, ?int $userId = null, ?int $branchId = null, bool $extendedColdStart = false): array
    {
        $feature = AiFeature::APOYO_INTERPRETACION;
        $model = AiModel::active()->where('slug', $feature->defaultModelSlug())->firstOrFail();

        $disk = Storage::disk($image->disk);
        $imagesB64 = [];
        foreach (array_slice($image->png_paths ?? [], 0, self::MAX_IMAGES) as $path) {
            if ($disk->exists($path)) {
                $imagesB64[] = base64_encode($disk->get($path));
            }
        }
        if (empty($imagesB64)) {
            throw new \RuntimeException(self::MSG_NO_IMAGES);
        }

        $started = microtime(true);
        $json = $this->callVertex($this->prompt($image->modality, $studyName, $clinicalInfo), $imagesB64, $extendedColdStart);
        $ms = (int) ((microtime(true) - $started) * 1000);

        $text = $this->parse($json);
        if (trim($text) === '') {
            // Solo la forma de la respuesta: el texto de la IA puede traer lo que se le mandó (revisión del 23-nov).
            Log::warning('MedGemma respuesta sin texto parseable', [
                'keys' => array_keys($json),
                'length' => strlen(json_encode($json, JSON_UNESCAPED_UNICODE) ?: ''),
            ]);
            throw new \RuntimeException('MedGemma no devolvió texto.');
        }

        $usage = $json['predictions'][0]['usage'] ?? ($json['usage'] ?? []);
        $inT = (int) ($usage['prompt_tokens'] ?? 0);
        $outT = (int) ($usage['completion_tokens'] ?? 0);
        if ($outT === 0) {
            $outT = (int) ceil(mb_strlen($text) / 4); // estimación si no viene usage
        }

        $log = $this->credits->chargeUsage(
            aiModel: $model, inputTokens: $inT, outputTokens: $outT, feature: $feature->value,
            userId: $userId, branchId: $branchId, context: 'medgemma', responseMs: $ms,
        );

        return [
            'report' => trim($text),
            'balance' => $this->credits->balance(),
            'log_id' => $log->id,
        ];
    }

    private function callVertex(string $prompt, array $imagesB64, bool $extendedColdStart = false): array
    {
        $cfg = config('services.medgemma');
        $host = $cfg['dedicated_dns'] ?: ($cfg['location'].'-aiplatform.googleapis.com');
        $url = sprintf(
            'https://%s/v1/projects/%s/locations/%s/endpoints/%s:predict',
            $host, $cfg['project_id'], $cfg['location'], $cfg['endpoint_id'],
        );

        $content = [['type' => 'text', 'text' => $prompt]];
        foreach ($imagesB64 as $b64) {
            $content[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,'.$b64]];
        }

        $payload = ['instances' => [[
            '@requestFormat' => 'chatCompletions',
            'messages' => [['role' => 'user', 'content' => $content]],
            'max_tokens' => 1200,
            'temperature' => 0.2,
            // Anti-degeneración: MedGemma entraba en bucle repitiendo la misma frase.
            // frequency/presence_penalty (OpenAI) + repetition_penalty (extensión vLLM) lo cortan.
            'frequency_penalty' => 1.0,
            'presence_penalty' => 0.8,
            'repetition_penalty' => 1.3,
        ]]];

        $token = $this->accessToken();
        // scale-from-zero: en modo síncrono ~70s; en async (runner con set_time_limit(0))
        // damos hasta ~6 min para cubrir el arranque en frío completo del endpoint vLLM 128k
        // (carga de modelo + warmup + captura de CUDA graph llega a tardar ~2-3 min, y Vertex
        // a veces lo reintenta tras un backoff). Cabe en el timeout de Cloud Run (600s).
        $wait = $extendedColdStart
            ? [5, 10, 15, 20, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30] // ~350s
            : [5, 10, 15, 20, 20];                                    // ~70s
        $resp = null;

        for ($i = 0; $i < count($wait); $i++) {
            // El arranque en frío corta la conexión a media respuesta (broken pipe / reset):
            // NO es un fallo definitivo, el endpoint sigue despertando. Lo tratamos como
            // "scale-up en progreso" y reintentamos en vez de abortar (bug del análisis #7).
            try {
                $resp = Http::withToken($token)->timeout(180)->post($url, $payload);
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                if ($i < count($wait) - 1) {
                    sleep($wait[$i]);

                    continue;
                }
                throw new \RuntimeException(self::MSG_STILL_WAKING);
            }

            if ($resp->successful()) {
                return $resp->json() ?? [];
            }
            $scaleUp = $resp->status() === 429 && stripos($resp->body(), 'scale-up') !== false;
            // 5xx transitorios durante el arranque (el proxy aún no enruta a la réplica) también se reintentan.
            $transient = in_array($resp->status(), [500, 502, 503, 504], true);
            if (! $scaleUp && ! $transient) {
                // Este mensaje va al registro (InterpretationAiController): estado, tipo y longitud, sin el cuerpo,
                // que puede repetir los datos clínicos del prompt. A la pantalla llega publicMessage().
                $sum = \App\Support\ThirdPartyLog::response($resp);
                throw new \RuntimeException(sprintf('MedGemma (Vertex) error %d (tipo %s, %d bytes)', $sum['status'], $sum['error_type'] ?? 'sin tipo', $sum['length']));
            }
            sleep($wait[$i]);
        }

        throw new \RuntimeException(self::MSG_STILL_WAKING);
    }

    /**
     * Pre-calienta el endpoint: dispara un predict mínimo (texto, max_tokens=1) para forzar el
     * scale-from-zero ANTES de que el médico pida el análisis real. NO cobra créditos. El efecto buscado
     * (arrancar la réplica) ocurre con solo tocar el endpoint, aunque esta llamada acabe en timeout/429.
     *
     * Distingue «encendiéndose» (timeout, 429, 5xx: el endpoint existe y está despertando) de «no
     * disponible» (sin token, 4xx de permisos o de endpoint): en ese caso la pantalla deja de esperar y
     * avisa. El detalle va al log, nunca a la respuesta.
     *
     * @return array{warm:bool,available:bool}
     */
    public function warmUp(): array
    {
        try {
            $token = $this->accessToken();
        } catch (\Throwable $e) {
            Log::warning('Apoyo IA: sin token para Vertex', ['error' => $e->getMessage()]);

            return ['warm' => false, 'available' => false];
        }

        $cfg = config('services.medgemma');
        $host = $cfg['dedicated_dns'] ?: ($cfg['location'].'-aiplatform.googleapis.com');
        $url = sprintf(
            'https://%s/v1/projects/%s/locations/%s/endpoints/%s:predict',
            $host, $cfg['project_id'], $cfg['location'], $cfg['endpoint_id'],
        );

        $payload = ['instances' => [[
            '@requestFormat' => 'chatCompletions',
            'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'ping']]]],
            'max_tokens' => 1,
            'temperature' => 0,
        ]]];

        try {
            // Timeout corto: solo queremos TOCAR el endpoint para que arranque. Si responde rápido,
            // ya estaba caliente; si no, el scale-up quedó disparado y el runner lo recogerá.
            $resp = Http::withToken($token)->timeout(8)->post($url, $payload);
        } catch (\Throwable) {
            // Timeout o conexión cortada: típico del arranque en frío.
            return ['warm' => false, 'available' => true];
        }

        if ($resp->successful()) {
            return ['warm' => true, 'available' => true];
        }
        // 429/5xx: despertando. Un 400 puede ser solo del «ping» mínimo: tampoco se da por caído.
        if (! in_array($resp->status(), [401, 403, 404], true)) {
            return ['warm' => false, 'available' => true];
        }

        // 401/403/404: cuenta sin permiso, endpoint borrado o mal configurado. Esperar no lo arregla.
        Log::warning('Apoyo IA: el endpoint de MedGemma rechazó el pre-calentamiento', \App\Support\ThirdPartyLog::response($resp));

        return ['warm' => false, 'available' => false];
    }

    /**
     * Token de Vertex: llave de cuenta de servicio (GOOGLE_VERTEX_CREDENTIALS, servidor) o metadata
     * server (Cloud Run). Conserva RuntimeException para no cambiar lo que esperan los llamadores.
     */
    private function accessToken(): string
    {
        try {
            return GoogleCloudToken::get();
        } catch (AiProviderException $e) {
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }
    }

    private function parse(array $json): string
    {
        // CLAVE: el endpoint dedicado (Vertex Model Garden + vLLM con @requestFormat chatCompletions)
        // serializa `predictions` como OBJETO (no array) → la ruta es predictions.choices.0...
        // Otros surfaces lo entregan como array (predictions.0...). Probamos ambos, en orden.
        $text = data_get($json, 'predictions.choices.0.message.content')
            ?? data_get($json, 'predictions.0.choices.0.message.content')
            ?? data_get($json, 'choices.0.message.content')
            ?? data_get($json, 'predictions.0.content.parts.0.text')
            ?? data_get($json, 'predictions.0.candidates.0.content.parts.0.text')
            ?? data_get($json, 'predictions.0.choices.0.text')
            ?? (is_string(data_get($json, 'predictions.0')) ? data_get($json, 'predictions.0') : null)
            ?? '';

        if (is_array($text)) {
            $text = json_encode($text, JSON_UNESCAPED_UNICODE);
        }
        $text = is_string($text) ? $text : '';

        // MedGemma 1.5 multimodal a veces antepone razonamiento ("thinking") antes del reporte real.
        // El reporte verdadero empieza en la ÚLTIMA aparición de "TÉCNICA"; recortamos hasta ahí.
        $offset = 0;
        $lastPos = false;
        while (($pos = stripos($text, 'TÉCNICA', $offset)) !== false) {
            $lastPos = $pos;
            $offset = $pos + 1;
        }
        if ($lastPos !== false && $lastPos > 0) {
            $cut = ($lastPos >= 2 && substr($text, $lastPos - 2, 2) === '**') ? $lastPos - 2 : $lastPos;
            $text = substr($text, $cut);
        }

        return trim($text);
    }

    private function prompt(?string $modality, string $studyName, ?string $clinical): string
    {
        $mod = $modality ? "Modalidad DICOM: {$modality}. " : '';
        // El nombre administrativo del estudio puede NO corresponder a la imagen subida
        // (p. ej. el registro dice "tomografía lumbar" pero la imagen es una tele de tórax).
        // Por eso se da SOLO como pista débil y se ordena priorizar lo que se ve.
        $hint = $studyName ? "Nombre administrativo del estudio (PISTA débil, puede no coincidir con la imagen): \"{$studyName}\". " : '';
        $ctx = $clinical ? "Información clínica: {$clinical}. " : '';

        return "Eres un médico radiólogo experto. Analiza ÚNICAMENTE la(s) imagen(es) adjunta(s). {$mod}"
            ."Identifica TÚ MISMO, a partir de la imagen, la región anatómica y la proyección reales; "
            ."NO asumas la región por el nombre del estudio. {$hint}{$ctx}\n"
            ."Redacta un BORRADOR de interpretación en español de México con estas secciones exactas:\n"
            ."TÉCNICA:\nHALLAZGOS:\nIMPRESIÓN:\n"
            ."Reglas estrictas: (1) describe SOLO lo que realmente observas en la imagen; "
            ."(2) NO repitas frases ni enumeres el mismo hallazgo más de una vez; "
            ."(3) sé conciso: máximo un párrafo breve por sección; "
            ."(4) si la imagen no coincide con el nombre administrativo, prioriza lo que ves y dilo. "
            ."Este es un borrador de APOYO que el médico revisará, corregirá y firmará — no es diagnóstico definitivo.";
    }
}
