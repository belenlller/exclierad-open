<?php

namespace App\Domain\Ai\Services;

use App\Domain\Ai\Exceptions\AiProviderException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente HTTP mínimo para la API de Gemini (generativelanguage). Soporta multimodal vía `parts`
 * (texto + inline_data con imágenes en base64). Devuelve el texto y el uso de tokens para que
 * AiCreditService cobre los créditos. No conoce de créditos ni de features: solo habla con Gemini.
 */
class GeminiClient
{
    /**
     * @param  array  $parts  partes del mensaje del usuario. Ej:
     *                        [['text' => '...'], ['inline_data' => ['mime_type' => 'image/jpeg', 'data' => '<base64>']]]
     * @param  array  $generationConfig  ej: ['temperature' => 0.1, 'responseMimeType' => 'application/json']
     * @return array{text:string,input_tokens:int,output_tokens:int,response_ms:int,raw:array}
     *
     * @throws AiProviderException
     */
    public function generateContent(
        string $modelString,
        array $parts,
        array $generationConfig = [],
        ?string $systemInstruction = null,
    ): array {
        $apiKey = config('services.gemini.api_key');
        if (empty($apiKey)) {
            throw new AiProviderException('GEMINI_API_KEY no configurada.', 500);
        }

        $base = rtrim((string) config('services.gemini.base_url'), '/');
        $url = "{$base}/models/{$modelString}:generateContent";

        $payload = [
            'contents' => [
                ['role' => 'user', 'parts' => $parts],
            ],
            'generationConfig' => array_merge(['temperature' => 0.2], $generationConfig),
        ];

        if ($systemInstruction !== null) {
            $payload['systemInstruction'] = ['parts' => [['text' => $systemInstruction]]];
        }

        $start = microtime(true);

        try {
            // La clave va como header (x-goog-api-key), no en la URL: así no queda en logs ni trazas.
            $response = Http::timeout((int) config('services.gemini.timeout', 120))
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->asJson()
                ->post($url, $payload);
        } catch (\Throwable $e) {
            throw new AiProviderException('No se pudo contactar a Gemini: '.$e->getMessage(), 502, $e);
        }

        $responseMs = (int) ((microtime(true) - $start) * 1000);

        if (! $response->successful()) {
            // Sin el cuerpo: el error puede repetir lo que se mandó (dictado, texto clínico).
            Log::warning('GeminiClient: respuesta no exitosa', ['model' => $modelString] + \App\Support\ThirdPartyLog::response($response));
            throw new AiProviderException("Gemini respondió {$response->status()}.", 502);
        }

        $data = $response->json() ?? [];

        // Extraer texto de las partes de la primera candidata.
        $text = '';
        foreach (($data['candidates'][0]['content']['parts'] ?? []) as $part) {
            if (isset($part['text'])) {
                $text .= $part['text'];
            }
        }

        $usage = $data['usageMetadata'] ?? [];

        return [
            'text' => $text,
            'input_tokens' => (int) ($usage['promptTokenCount'] ?? 0),
            'output_tokens' => (int) ($usage['candidatesTokenCount'] ?? 0),
            'response_ms' => $responseMs,
            'raw' => $data,
        ];
    }
}
