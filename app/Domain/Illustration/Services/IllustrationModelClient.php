<?php

namespace App\Domain\Illustration\Services;

use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Services\GeminiClient;
use App\Domain\Illustration\Exceptions\IllustrationRefusedException;
use App\Domain\Illustration\IllustrationStage;
use App\Domain\Illustration\MammographyFinding;

/**
 * Edición de imagen con Gemini (`generateContent` con salida TEXT+IMAGE) sobre el recorte de la
 * zona. Reutiliza `GeminiClient` (misma llave, cabecera `x-goog-api-key`, sin la llave en la URL).
 *
 * La instrucción se arma aquí y se archiva LITERAL: es lo que permite reconstruir qué se le pidió al
 * modelo. Está en inglés (el modelo lo sigue mejor) y no lleva ningún dato de la paciente.
 */
class IllustrationModelClient
{
    public function __construct(private readonly GeminiClient $gemini) {}

    public function isConfigured(): bool
    {
        return trim((string) config('services.gemini.api_key')) !== '';
    }

    public function model(): string
    {
        return (string) config('services.illustration.image_model', 'gemini-3-pro-image');
    }

    /**
     * Instrucción literal. El círculo va en porcentajes del recorte que recibe el modelo.
     *
     * @param  array{side: int, ccx: float, ccy: float, r: float}  $g
     */
    public function instruction(MammographyFinding $finding, IllustrationStage $stage, array $g): string
    {
        $side = max(1, (int) $g['side']);
        $cx = (int) round(100 * $g['ccx'] / $side);
        $cy = (int) round(100 * $g['ccy'] / $side);
        $r = (int) round(100 * $g['r'] / $side);
        $stageName = match ($stage) {
            IllustrationStage::INICIAL => 'early',
            IllustrationStage::INTERMEDIA => 'intermediate',
            IllustrationStage::AVANZADA => 'advanced',
        };

        return 'This image is a square crop of a grayscale digital mammogram (an X-ray of breast tissue). '
            ."Create an EDUCATIONAL ILLUSTRATION of how this type of finding ({$finding->modelName()}) typically appears "
            ."at an {$stageName} stage in general. It is not a prediction and not a diagnosis for this person. "
            ."Edit ONLY inside a circle centered at {$cx}% of the width from the left and {$cy}% of the height from the top, "
            ."with a radius of {$r}% of the image width. Inside that circle, {$finding->modelInstruction($stage)} "
            .'Outside that circle keep every pixel exactly as it is: the same breast tissue, edges, skin line, brightness, '
            .'contrast, orientation and scale. Do not redraw, move, crop, zoom or rescale the image. '
            .'Keep the realistic look of a mammogram: grayscale only, X-ray texture, no color. '
            .'Do not add any text, letters, numbers, labels, arrows, markers or watermark. '
            .'Return one image with exactly the same framing.';
    }

    /**
     * Llama al modelo con el recorte y la instrucción.
     *
     * @return array{binary: string, mime: string, input_tokens: int, output_tokens: int, response_ms: int, text: string}
     *
     * @throws IllustrationRefusedException si la respuesta no trae imagen
     * @throws AiProviderException ante fallas técnicas (red, HTTP no exitoso)
     */
    public function edit(string $pngCrop, string $instruction): array
    {
        $res = $this->gemini->generateContent(
            $this->model(),
            [
                ['text' => $instruction],
                ['inline_data' => ['mime_type' => 'image/png', 'data' => base64_encode($pngCrop)]],
            ],
            [
                'responseModalities' => ['TEXT', 'IMAGE'],
                // Baja: se busca fidelidad al recorte, no creatividad.
                'temperature' => (float) config('services.illustration.temperature', 0.3),
            ],
        );

        $raw = $res['raw'] ?? [];
        $usage = ['input_tokens' => (int) $res['input_tokens'], 'output_tokens' => (int) $res['output_tokens']];

        foreach (($raw['candidates'][0]['content']['parts'] ?? []) as $part) {
            $inline = $part['inlineData'] ?? $part['inline_data'] ?? null;
            $data = $inline['data'] ?? null;
            if (! $data) {
                continue;
            }
            $binary = base64_decode((string) $data, true);
            if ($binary !== false && @getimagesizefromstring($binary) !== false) {
                return [
                    'binary' => $binary,
                    'mime' => (string) ($inline['mimeType'] ?? $inline['mime_type'] ?? 'image/png'),
                    ...$usage,
                    'response_ms' => (int) $res['response_ms'],
                    'text' => mb_substr((string) $res['text'], 0, 300),
                ];
            }
        }

        // Sin imagen = el modelo no editó. Se archiva el motivo tal como venga.
        $motivo = $raw['promptFeedback']['blockReason'] ?? ($raw['candidates'][0]['finishReason'] ?? null);
        $texto = trim((string) $res['text']);

        throw new IllustrationRefusedException(trim(
            'El modelo no devolvió imagen.'
            .($motivo ? " Motivo técnico: {$motivo}." : '')
            .($texto !== '' ? ' '.mb_substr($texto, 0, 200) : ''),
        ), $usage);
    }
}
