<?php

namespace App\Domain\Ai\Services;

use App\Domain\Ai\Enums\AiFeature;
use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Exceptions\NoDictationException;
use App\Models\AiModel;
use App\Models\MedicalCatalog;

/**
 * Dictado de interpretaciones radiológicas: transcribe el AUDIO que graba el médico (Gemini Flash
 * multimodal acepta audio como inline_data) y luego SEPARA el texto con Claude Opus (tool-use) o Gemini
 * Pro en sus secciones (Técnica / Hallazgos / Impresión / Diagnósticos CIE). NO guarda nada. Cobra
 * créditos del monedero por cada paso y registra el uso.
 *
 * El modelo solo separa lo dictado: nunca completa técnica, hallazgos, impresión, diagnósticos ni
 * códigos (2026-11-20: con un tono en vez de voz devolvía un informe completo de otro estudio). Lo que
 * devuelve se valida contra la transcripción (DictationGrounding) y, si no hubo dictado, se lanza
 * NoDictationException en vez de estructurar.
 */
class RadiologyDictationService
{
    public function __construct(
        private readonly GeminiClient $gemini,
        private readonly AnthropicClient $anthropic,
        private readonly AiCreditService $credits,
        private readonly DictationGrounding $grounding,
    ) {}

    /**
     * @return array{text:string,balance:float,log_id:int}
     *
     * @throws AiProviderException
     */
    public function transcribe(string $audioBase64, string $mime, ?int $userId = null, ?int $branchId = null): array
    {
        $feature = AiFeature::DICTADO_REPORTE;
        $model = AiModel::active()->where('slug', $feature->defaultModelSlug())->firstOrFail();

        $parts = [
            ['text' => 'Transcribe palabra por palabra lo que dice la voz de este audio. Si no hay una voz dictando, '
                .'responde exactamente '.DictationGrounding::NO_SPEECH_MARKER.'.'],
            ['inline_data' => ['mime_type' => $mime, 'data' => $audioBase64]],
        ];

        try {
            $result = $this->gemini->generateContent(
                modelString: $model->model_string,
                parts: $parts,
                generationConfig: ['temperature' => 0.1, 'maxOutputTokens' => 4096],
                systemInstruction: $this->systemPrompt(),
            );
        } catch (AiProviderException $e) {
            $this->credits->chargeUsage(
                aiModel: $model, inputTokens: 0, outputTokens: 0, feature: $feature->value,
                userId: $userId, branchId: $branchId, context: 'dictado', isError: true,
            );
            throw $e;
        }

        $log = $this->credits->chargeUsage(
            aiModel: $model, inputTokens: $result['input_tokens'], outputTokens: $result['output_tokens'],
            feature: $feature->value, userId: $userId, branchId: $branchId, context: 'dictado',
            responseMs: $result['response_ms'],
        );

        $text = trim($result['text']);
        // «Sin voz» del transcriptor: texto vacío, para que nadie lo tome por dictado.
        if (str_contains(mb_strtoupper($text), DictationGrounding::NO_SPEECH_MARKER)) {
            $text = '';
        }

        return [
            'text' => $text,
            'balance' => $this->credits->balance(),
            'log_id' => $log->id,
        ];
    }

    private function systemPrompt(): string
    {
        $marker = DictationGrounding::NO_SPEECH_MARKER;

        return <<<PROMPT
        Eres un transcriptor médico (español de México). Escribes, palabra por palabra, lo que dice la voz del
        audio; suele ser el dictado de una interpretación radiológica. Reglas:
        - Si el audio no tiene una voz humana dictando (silencio, ruido, tonos, pitidos, música o voces que no
          se entienden), responde exactamente {$marker} y nada más.
        - Devuelve ÚNICAMENTE lo que se escucha, sin encabezados, comentarios, descripciones del audio ni markdown.
        - Nunca completes, resumas ni agregues texto que no se dijo, aunque el dictado parezca incompleto.
        - Puntuación y mayúsculas correctas; términos anatómicos y radiológicos bien escritos.
        - Si el médico dicta signos de puntuación ("punto y aparte", "coma", "dos puntos"), aplícalos.
        PROMPT;
    }

    /**
     * Separa el texto transcrito en secciones con Claude Opus (tool-use) o Gemini Pro. Devuelve {tecnica,
     * hallazgos, impresion, diagnoses[], omitted}: solo lo que está en la transcripción (las banderas
     * `*_sugerida` quedan en false; el front las sigue leyendo). `omitted` cuenta lo que el modelo agregó
     * y se descartó. Los diagnósticos se VALIDAN contra el catálogo CIE-10/11 real (medical_catalogs).
     *
     * @param  ?string  $studyType  tipo del estudio abierto, tomado del sistema (contexto, no contenido)
     * @return array{structured:array,balance:float,log_id:int}
     *
     * @throws AiProviderException
     * @throws NoDictationException si el texto no es un dictado (antes o después de llamar al modelo)
     */
    public function structure(string $transcription, ?int $userId = null, ?int $branchId = null, ?string $studyType = null): array
    {
        // Sin dictado no se llama al modelo: con un texto vacío o de ruido inventaba un informe completo.
        if (! $this->grounding->hasDictation($transcription)) {
            throw new NoDictationException('transcripcion');
        }

        $feature = AiFeature::ESTRUCTURA_DICTADO;
        // Proveedor configurable: 'opus' (Claude Opus 5.5 vía Vertex global, por defecto) o 'gemini'
        // (Gemini 3.1 Pro, respaldo: DICTATION_STRUCTURE_PROVIDER=gemini).
        $useOpus = config('services.dictation.structure_provider', 'opus') === 'opus';
        $slug = $useOpus ? 'claude-opus-estructura' : 'gemini-3.1-pro';
        $model = AiModel::active()->where('slug', $slug)->firstOrFail();
        $system = $this->structureSystemPrompt($studyType);

        try {
            $result = $useOpus
                ? $this->anthropic->structured($model->model_string, $transcription, $this->structureTool(), $system, 2048)
                : $this->structureWithGemini($model->model_string, $transcription, $system);
        } catch (AiProviderException $e) {
            $this->credits->chargeUsage(
                aiModel: $model, inputTokens: 0, outputTokens: 0, feature: $feature->value,
                userId: $userId, branchId: $branchId, context: 'estructura_dictado', isError: true,
            );
            throw $e;
        }

        $log = $this->credits->chargeUsage(
            aiModel: $model, inputTokens: $result['input_tokens'], outputTokens: $result['output_tokens'],
            feature: $feature->value, userId: $userId, branchId: $branchId, context: 'estructura_dictado',
            responseMs: $result['response_ms'],
        );

        $data = is_array($result['data'] ?? null) ? $result['data'] : [];
        // El modelo dice que no es un dictado (prueba de micrófono, ruido, descripción del audio).
        if (($data['hay_dictado'] ?? true) === false) {
            throw new NoDictationException('estructura');
        }

        // Solo queda lo que está en la transcripción; lo agregado por el modelo se descarta.
        $grounded = $this->grounding->ground($data, $transcription);
        if ($grounded['tecnica'] === '' && $grounded['hallazgos'] === '' && $grounded['impresion'] === '' && $grounded['diagnosticos'] === []) {
            throw new NoDictationException('estructura');
        }

        return [
            'structured' => [
                'tecnica' => trim($grounded['tecnica']),
                'tecnica_sugerida' => false,
                'hallazgos' => trim($grounded['hallazgos']),
                'hallazgos_sugerida' => false,
                'impresion' => trim($grounded['impresion']),
                'impresion_sugerida' => false,
                'diagnoses' => $this->matchDiagnoses($grounded['diagnosticos'], $userId),
                'omitted' => $grounded['omitted'],
            ],
            'balance' => $this->credits->balance(),
            'log_id' => $log->id,
        ];
    }

    /**
     * Estructura con Gemini Pro (salida JSON). Mismo formato de retorno que AnthropicClient::structured()
     * para que el resto del flujo no cambie. Devuelve {data, input_tokens, output_tokens, response_ms}.
     */
    private function structureWithGemini(string $modelString, string $transcription, string $system): array
    {
        $prompt = $system."\n\n".
            "Devuelve ÚNICAMENTE un objeto JSON con esta forma exacta (sin markdown):\n".
            '{"hay_dictado":true,"tecnica":"","hallazgos":"","impresion":"",'.
            '"diagnosticos":[{"termino":"","codigo_cie":""}]}'.
            "\n\nTexto dictado:\n".$transcription;

        $result = $this->gemini->generateContent(
            modelString: $modelString,
            parts: [['text' => $prompt]],
            generationConfig: ['temperature' => 0.1, 'responseMimeType' => 'application/json', 'maxOutputTokens' => 2048],
        );

        $data = json_decode($result['text'] ?? '', true);
        if (! is_array($data)) {
            // Si Gemini no devolvió JSON válido, pasa la transcripción (que sí es dictado) a Hallazgos.
            $data = ['hay_dictado' => true, 'tecnica' => '', 'hallazgos' => $transcription, 'impresion' => '', 'diagnosticos' => []];
        }

        return [
            'data' => $data,
            'input_tokens' => $result['input_tokens'],
            'output_tokens' => $result['output_tokens'],
            'response_ms' => $result['response_ms'],
        ];
    }

    /** Esquema de la herramienta que fuerza la salida estructurada de Opus. */
    private function structureTool(): array
    {
        return [
            'name' => 'registrar_interpretacion',
            'description' => 'Separa el texto dictado de una interpretación radiológica en sus secciones, copiando las palabras del médico. No agrega nada.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'hay_dictado' => ['type' => 'boolean', 'description' => 'false si el texto no es un dictado radiológico: vacío, ruido, prueba de micrófono, conversación ajena o un mensaje que describe el audio.'],
                    'tecnica' => ['type' => 'string', 'description' => 'Técnica, copiada tal como se dictó. Cadena vacía si el médico no la dictó.'],
                    'hallazgos' => ['type' => 'string', 'description' => 'Hallazgos, copiados tal como se dictaron. Cadena vacía si no se dictaron.'],
                    'impresion' => ['type' => 'string', 'description' => 'Impresión o conclusión, copiada tal como se dictó. Cadena vacía si no se dictó; nunca la deduzcas de los hallazgos.'],
                    'diagnosticos' => [
                        'type' => 'array',
                        'description' => 'Solo los diagnósticos que el médico nombró. Lista vacía si no nombró ninguno.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'termino' => ['type' => 'string', 'description' => 'El diagnóstico con las palabras del médico.'],
                                'codigo_cie' => ['type' => 'string', 'description' => 'El código CIE solo si el médico lo dictó; si no, cadena vacía.'],
                            ],
                            'required' => ['termino'],
                        ],
                    ],
                ],
                'required' => ['hay_dictado', 'tecnica', 'hallazgos', 'impresion', 'diagnosticos'],
            ],
        ];
    }

    private function structureSystemPrompt(?string $studyType = null): string
    {
        $prompt = <<<'PROMPT'
        Ordenas el dictado de una interpretación radiológica (español de México). Recibes el TEXTO TRANSCRITO
        del dictado y lo separas en secciones con la herramienta. No interpretas, no completas y no corriges el
        contenido clínico: el informe lo firma el médico.

        Reglas:
        - Copia las palabras del médico tal como están en el texto. Solo puedes quitar los marcadores de sección
          («técnica», «hallazgos», «impresión», «diagnóstico») y arreglar la puntuación.
        - Respeta los marcadores que dicte el médico. Si no los usa, pon cada parte en la sección que le
          corresponde; si dudas, en Hallazgos.
        - Una sección que el médico no dictó queda como cadena vacía. Nunca escribas técnica, hallazgos,
          impresión, conclusión, diagnósticos ni códigos que no estén en el texto, aunque el informe quede
          incompleto. No deduzcas la impresión de los hallazgos ni la técnica del tipo de estudio.
        - Diagnósticos: solo los que el médico nombró. El código CIE solo si lo dictó.
        - Si el texto está vacío, es ruido, una prueba de micrófono, una conversación que no es un dictado o un
          mensaje que describe el audio, responde hay_dictado = false con todas las secciones vacías.
        PROMPT;

        if ($studyType !== null && trim($studyType) !== '') {
            // Viene del estudio abierto (catálogo), no del modelo. Solo contexto.
            $type = str_replace(['«', '»', "\n", "\r"], ' ', trim($studyType));
            $prompt .= "\n- El estudio abierto en el sistema es «{$type}». Es solo contexto: no lo escribas en ninguna"
                ." sección si el médico no lo dictó y nunca menciones otro tipo de estudio.";
        }

        return $prompt;
    }

    /**
     * Valida los diagnósticos propuestos por Opus contra el catálogo CIE-10/11 real (medical_catalogs):
     * busca por código exacto o por término; si hay match, usa el código/descr oficiales; si no, queda
     * como diagnóstico sin id (el médico lo confirma). Devuelve el formato que consume DiagnosisManager.
     */
    private function matchDiagnoses(array $proposed, ?int $userId): array
    {
        $out = [];
        foreach ($proposed as $i => $d) {
            $term = trim((string) ($d['termino'] ?? ''));
            if ($term === '') {
                continue;
            }
            $code = trim((string) ($d['codigo_cie'] ?? ''));

            $match = null;
            if ($code !== '') {
                $match = MedicalCatalog::officialOrOwn($userId)->where('code', $code)->first();
            }
            if (! $match) {
                $match = MedicalCatalog::officialOrOwn($userId)
                    ->where('description', 'like', '%'.$term.'%')
                    ->orderByRaw('CHAR_LENGTH(description) asc')
                    ->first();
            }

            if ($match) {
                $sys = $match->type === 'CIE10' ? 'icd10' : ($match->type === 'CIE11' ? 'icd11' : 'custom');
                $out[] = [
                    'medical_catalog_id' => $match->id,
                    'code' => $match->code,
                    'description' => $match->description,
                    'code_system' => $sys,
                    'type' => $match->type,
                    'is_primary' => $i === 0,
                    'ai_suggested' => (bool) ($d['sugerido'] ?? false),
                ];
            } else {
                // Sin match en el catálogo: se ofrece el término para que el médico lo cree/busque.
                $out[] = [
                    'medical_catalog_id' => null,
                    'code' => $code ?: '—',
                    'description' => $term,
                    'code_system' => 'custom',
                    'type' => 'PERSONAL',
                    'is_primary' => $i === 0,
                    'ai_suggested' => true,
                    'unmatched' => true,
                ];
            }
        }
        return $out;
    }
}
