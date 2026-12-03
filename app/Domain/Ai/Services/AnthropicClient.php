<?php

namespace App\Domain\Ai\Services;

use App\Domain\Ai\Exceptions\AiProviderException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente HTTP mínimo para la API de Claude (Anthropic Messages). Pensado para SALIDA ESTRUCTURADA
 * vía tool-use: se le pasa un esquema de herramienta y Claude devuelve un objeto JSON en el `input`
 * de esa herramienta. Devuelve el input del tool + uso de tokens para que AiCreditService cobre.
 * No conoce de créditos: solo habla con Anthropic.
 *
 * Claude Opus 5.5 RECHAZA `tool_choice` {"type":"tool"} y {"type":"any"} (400), y las salidas
 * estructuradas (`output_config.format`) están bloqueadas por política de organización en Vertex.
 * Por eso se usa `tool_choice` {"type":"auto"} con UNA sola herramienta, se instruye en el system
 * prompt que DEBE responder llamándola, y si la respuesta no trae `tool_use` se reintenta UNA vez
 * con un recordatorio explícito.
 */
class AnthropicClient
{
    /**
     * Ejecuta una llamada con una herramienta (tool_choice auto + instrucción) y devuelve el `input`
     * (objeto estructurado) que Claude pasó a esa herramienta.
     *
     * @param  array  $tool  esquema de la herramienta: ['name'=>..., 'description'=>..., 'input_schema'=>[...]]
     * @return array{data:array,input_tokens:int,output_tokens:int,response_ms:int,raw:array}
     *
     * @throws AiProviderException
     */
    public function structured(
        string $modelString,
        string $userText,
        array $tool,
        ?string $systemPrompt = null,
        int $maxTokens = 4096,
    ): array {
        $toolName = (string) $tool['name'];

        $instruction = "Debes responder EXCLUSIVAMENTE llamando a la herramienta `{$toolName}` con todos sus "
            .'campos requeridos. No respondas con texto libre.';
        $system = $systemPrompt !== null && $systemPrompt !== ''
            ? $systemPrompt."\n\n".$instruction
            : $instruction;

        [$url, $request, $basePayload] = $this->endpoint($modelString);

        $payload = array_merge($basePayload, [
            'max_tokens' => $maxTokens,
            // Sin `temperature`: Claude Opus 4.7+ responde 400 («temperature is deprecated») si se envía.
            'system' => $system,
            'tools' => [$tool],
            // Opus 5.5 no acepta type "tool"/"any" → "auto" + instrucción en el system prompt.
            'tool_choice' => ['type' => 'auto'],
            'messages' => [
                ['role' => 'user', 'content' => $userText],
            ],
        ]);

        $start = microtime(true);
        $inputTokens = 0;
        $outputTokens = 0;

        $data = $this->send($request, $url, $payload, $modelString);
        $inputTokens += (int) ($data['usage']['input_tokens'] ?? 0);
        $outputTokens += (int) ($data['usage']['output_tokens'] ?? 0);
        $toolInput = $this->extractToolInput($data, $toolName);

        if ($toolInput === null) {
            // Un solo reintento con recordatorio explícito.
            Log::info('AnthropicClient: respuesta sin tool_use; reintentando con recordatorio', [
                'model' => $modelString,
                'stop_reason' => $data['stop_reason'] ?? null,
            ]);
            $payload['messages'] = [
                ['role' => 'user', 'content' => $userText."\n\nRECORDATORIO: tu respuesta anterior no llamó a la "
                    ."herramienta `{$toolName}`. Responde ÚNICAMENTE llamando a `{$toolName}`."],
            ];
            $data = $this->send($request, $url, $payload, $modelString);
            $inputTokens += (int) ($data['usage']['input_tokens'] ?? 0);
            $outputTokens += (int) ($data['usage']['output_tokens'] ?? 0);
            $toolInput = $this->extractToolInput($data, $toolName);
        }

        if ($toolInput === null) {
            throw new AiProviderException('Claude no devolvió la salida estructurada esperada.', 502);
        }

        return [
            'data' => $toolInput,
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'response_ms' => (int) ((microtime(true) - $start) * 1000),
            'raw' => $data,
        ];
    }

    /**
     * URL, request autenticado y campos base del payload según la vía (Vertex o API directa).
     *
     * @return array{0:string,1:PendingRequest,2:array}
     */
    private function endpoint(string $modelString): array
    {
        // En Vertex el modelo va en la URL y se usa `anthropic_version`; en la API directa va `model`.
        if ((bool) config('services.anthropic.use_vertex', true)) {
            $region = (string) config('services.anthropic.vertex_region', 'global');
            $project = (string) config('services.anthropic.vertex_project');
            // El endpoint `global` no lleva prefijo de región en el host (us-east5 tiene cuota 0 en el proyecto de Google Cloud configurado).
            $host = $region === 'global' ? 'aiplatform.googleapis.com' : "{$region}-aiplatform.googleapis.com";
            $url = sprintf(
                'https://%s/v1/projects/%s/locations/%s/publishers/anthropic/models/%s:rawPredict',
                $host, $project, $region, $modelString,
            );

            return [$url, Http::withToken($this->vertexToken()), ['anthropic_version' => 'vertex-2023-10-16']];
        }

        $apiKey = config('services.anthropic.api_key');
        if (empty($apiKey)) {
            throw new AiProviderException('ANTHROPIC_API_KEY no configurada.', 500);
        }
        $base = rtrim((string) config('services.anthropic.base_url'), '/');
        $request = Http::withHeaders([
            'x-api-key' => $apiKey,
            'anthropic-version' => (string) config('services.anthropic.version', '2023-06-01'),
        ]);

        return ["{$base}/messages", $request, ['model' => $modelString]];
    }

    /** POST y validación del status; devuelve el JSON decodificado. */
    private function send(PendingRequest $request, string $url, array $payload, string $modelString): array
    {
        try {
            $response = $request->timeout((int) config('services.anthropic.timeout', 120))
                ->asJson()->post($url, $payload);
        } catch (\Throwable $e) {
            throw new AiProviderException('No se pudo contactar a Claude: '.$e->getMessage(), 502, $e);
        }

        if (! $response->successful()) {
            // Sin el cuerpo: el error puede repetir lo que se mandó (dictado, texto clínico).
            Log::warning('AnthropicClient: respuesta no exitosa', ['model' => $modelString] + \App\Support\ThirdPartyLog::response($response));
            throw new AiProviderException("Claude respondió {$response->status()}.", 502);
        }

        return $response->json() ?? [];
    }

    /** Input del bloque tool_use de la herramienta pedida (o el primero si no trae nombre); null si no hay. */
    private function extractToolInput(array $data, string $toolName): ?array
    {
        foreach (($data['content'] ?? []) as $block) {
            if (($block['type'] ?? null) === 'tool_use' && (($block['name'] ?? $toolName) === $toolName)) {
                return is_array($block['input'] ?? null) ? $block['input'] : [];
            }
        }

        return null;
    }

    /**
     * Token OAuth (scope cloud-platform) para Vertex: llave de cuenta de servicio en el servidor
     * (GOOGLE_VERTEX_CREDENTIALS) o, en Cloud Run, la SA de runtime vía metadata server.
     */
    private function vertexToken(): string
    {
        return GoogleCloudToken::get();
    }
}
