<?php

namespace App\Domain\Ai\Services;

use App\Domain\Ai\Enums\AiFeature;
use App\Domain\Ai\Exceptions\AiProviderException;
use App\Models\AiModel;

/**
 * Extrae datos de paciente a partir de la FOTO de un documento de identidad (INE, IFE, credencial
 * escolar, pasaporte, etc.) usando Gemini Flash multimodal. No usa OCR con plantillas: el modelo
 * "lee" cualquier documento. Devuelve un borrador editable para que recepción confirme — NO crea
 * el paciente. Cobra créditos del monedero de la clínica y registra el uso en la bitácora.
 */
class PatientIdExtractorService
{
    /** Campos del esquema `patients` que intentamos prellenar desde la identificación. */
    private const PATIENT_FIELDS = [
        'first_name', 'paternal_last_name', 'maternal_last_name',
        'gender', 'birth_date', 'state', 'municipality', 'address',
    ];

    public function __construct(
        private readonly GeminiClient $gemini,
        private readonly AiCreditService $credits,
    ) {}

    /**
     * @return array{fields:array<string,mixed>,confidence:array<string,float>,document_type:string,curp:?string,balance:float,log_id:int}
     *
     * @throws AiProviderException
     */
    public function extract(string $imageBase64, string $mime, ?int $userId = null, ?int $branchId = null): array
    {
        $feature = AiFeature::CAPTURA_ID_PACIENTE;
        $model = AiModel::active()->where('slug', $feature->defaultModelSlug())->firstOrFail();

        $parts = [
            ['text' => $this->userPrompt()],
            ['inline_data' => ['mime_type' => $mime, 'data' => $imageBase64]],
        ];

        try {
            $result = $this->gemini->generateContent(
                modelString: $model->model_string,
                parts: $parts,
                generationConfig: [
                    'temperature' => 0.1,
                    'responseMimeType' => 'application/json',
                    'maxOutputTokens' => 2048,
                ],
                systemInstruction: $this->systemPrompt(),
            );
        } catch (AiProviderException $e) {
            // Registrar el intento fallido sin cobrar créditos.
            $this->credits->chargeUsage(
                aiModel: $model,
                inputTokens: 0,
                outputTokens: 0,
                feature: $feature->value,
                userId: $userId,
                branchId: $branchId,
                context: 'captura_id',
                isError: true,
            );
            throw $e;
        }

        // Cobro real (créditos según tokens consumidos) + bitácora.
        $log = $this->credits->chargeUsage(
            aiModel: $model,
            inputTokens: $result['input_tokens'],
            outputTokens: $result['output_tokens'],
            feature: $feature->value,
            userId: $userId,
            branchId: $branchId,
            context: 'captura_id',
            responseMs: $result['response_ms'],
        );

        $parsed = $this->parse($result['text']);

        return [
            'fields' => $parsed['fields'],
            'confidence' => $parsed['confidence'],
            'document_type' => $parsed['document_type'],
            'curp' => $parsed['curp'],
            'balance' => $this->credits->balance(),
            'log_id' => $log->id,
        ];
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
        Eres un asistente experto en leer documentos de identidad mexicanos (INE, IFE, credencial escolar,
        pasaporte, licencia, cédula). Extraes datos de la FOTO del documento y respondes ÚNICAMENTE con un
        objeto JSON válido, sin markdown ni texto adicional. Si un dato no es legible o no aparece, déjalo en
        null. No inventes datos. Normaliza nombres a Mayúsculas/minúsculas correctas (no TODO MAYÚSCULAS).
        PROMPT;
    }

    private function userPrompt(): string
    {
        return <<<'PROMPT'
        Devuelve este JSON exacto:
        {
          "document_type": "INE | IFE | credencial_escolar | pasaporte | licencia | otro | desconocido",
          "curp": "CURP si aparece, si no null",
          "fields": {
            "first_name": "nombre(s) de pila",
            "paternal_last_name": "apellido paterno",
            "maternal_last_name": "apellido materno o null",
            "gender": "M, F u O (deriva del sexo si aparece, si no null)",
            "birth_date": "AAAA-MM-DD o null",
            "state": "estado/entidad o null",
            "municipality": "municipio/delegación o null",
            "address": "domicilio completo en una línea o null"
          },
          "confidence": {
            "first_name": 0.0, "paternal_last_name": 0.0, "maternal_last_name": 0.0,
            "gender": 0.0, "birth_date": 0.0, "state": 0.0, "municipality": 0.0, "address": 0.0
          }
        }
        Cada confidence es un número 0.0–1.0 que indica qué tan seguro estás de ese campo.
        PROMPT;
    }

    /**
     * @return array{fields:array<string,mixed>,confidence:array<string,float>,document_type:string,curp:?string}
     */
    private function parse(string $text): array
    {
        // Quitar posibles cercos de markdown por si el modelo los agrega.
        $clean = trim(preg_replace('/```(?:json)?/i', '', $text));
        $decoded = json_decode($clean, true);

        if (! is_array($decoded)) {
            throw new AiProviderException('La respuesta de Gemini no es JSON válido.', 422);
        }

        $rawFields = is_array($decoded['fields'] ?? null) ? $decoded['fields'] : [];
        $rawConf = is_array($decoded['confidence'] ?? null) ? $decoded['confidence'] : [];

        $fields = [];
        $confidence = [];
        foreach (self::PATIENT_FIELDS as $key) {
            $value = $rawFields[$key] ?? null;
            $fields[$key] = is_string($value) ? trim($value) : $value;
            $confidence[$key] = isset($rawConf[$key]) ? (float) $rawConf[$key] : 0.0;
        }

        // El prompt pide M/F/O directo. Si llega otra cosa, no adivinamos (en INE "M"=Mujer es ambiguo): null.
        if (! in_array($fields['gender'], ['M', 'F', 'O'], true)) {
            $fields['gender'] = null;
        }

        return [
            'fields' => $fields,
            'confidence' => $confidence,
            'document_type' => (string) ($decoded['document_type'] ?? 'desconocido'),
            'curp' => isset($decoded['curp']) && is_string($decoded['curp']) ? trim($decoded['curp']) : null,
        ];
    }
}
