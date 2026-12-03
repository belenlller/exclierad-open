<?php

namespace Database\Seeders;

use App\Models\AiModel;
use App\Models\AiProvider;
use Illuminate\Database\Seeder;

/**
 * Catálogo de proveedores y modelos de IA con su tarifa. Idempotente (updateOrCreate): seguro de
 * correr varias veces y sobre BD existente.
 *
 * NOTA: los precios del proveedor (USD/1M tokens) y la conversión a créditos son editables desde el
 * panel admin de créditos. Verifica las tarifas vigentes de Gemini antes de producción.
 */
class AiModelsSeeder extends Seeder
{
    public function run(): void
    {
        $google = AiProvider::updateOrCreate(
            ['slug' => 'google'],
            ['name' => 'Google (Gemini)', 'is_active' => true],
        );

        $models = [
            [
                // Gemini 3.8 Flash — sustituye a gemini-2.5-flash (acceso restringido). Tarifa
                // introductoria del proveedor 0.75/3.75 USD por 1M tokens; créditos editables en panel.
                'slug' => 'gemini-3.8-flash',
                'model_string' => 'gemini-3.8-flash',
                'display_name' => 'Gemini 3.8 Flash',
                'provider_input_price' => 0.75,
                'provider_output_price' => 3.75,
                'credits_per_1k_input' => 0.25,
                'credits_per_1k_output' => 0.60,
                'supports_vision' => true,
            ],
            [
                'slug' => 'gemini-2.5-flash',
                'is_active' => false, // acceso restringido por Google; sustituido (2026-09-23)
                'model_string' => 'gemini-2.5-flash',
                'display_name' => 'Gemini 2.5 Flash',
                'provider_input_price' => 0.30,   // USD / 1M tokens (verificar)
                'provider_output_price' => 2.50,
                'credits_per_1k_input' => 0.10,
                'credits_per_1k_output' => 0.40,
                'supports_vision' => true,
            ],
            [
                'slug' => 'gemini-2.5-flash-lite',
                'is_active' => false, // acceso restringido por Google; sustituido (2026-09-23)
                'model_string' => 'gemini-2.5-flash-lite',
                'display_name' => 'Gemini 2.5 Flash Lite',
                'provider_input_price' => 0.10,
                'provider_output_price' => 0.40,
                'credits_per_1k_input' => 0.05,
                'credits_per_1k_output' => 0.20,
                'supports_vision' => true,
            ],
            [
                'slug' => 'gemini-2.5-pro',
                'is_active' => false, // acceso restringido por Google; sustituido (2026-09-23)
                'model_string' => 'gemini-2.5-pro',
                'display_name' => 'Gemini 2.5 Pro',
                'provider_input_price' => 1.25,
                'provider_output_price' => 10.00,
                'credits_per_1k_input' => 0.50,
                'credits_per_1k_output' => 2.00,
                'supports_vision' => true,
            ],
            [
                // Gemini 3.1 Flash Lite — TRANSCRIPCIÓN del dictado (rápido). Tarifa aprox; editable.
                'slug' => 'gemini-3.1-flash-lite',
                'model_string' => 'gemini-3.1-flash-lite',
                'display_name' => 'Gemini 3.1 Flash Lite',
                'provider_input_price' => 0.10,
                'provider_output_price' => 0.40,
                'credits_per_1k_input' => 0.05,
                'credits_per_1k_output' => 0.20,
                'supports_vision' => true,
            ],
            [
                // Gemini 3.1 Pro — ESTRUCTURA del dictado. Tarifa aprox; editable.
                'slug' => 'gemini-3.1-pro',
                'model_string' => 'gemini-3.1-pro-preview',
                'display_name' => 'Gemini 3.1 Pro',
                'provider_input_price' => 2.00,
                'provider_output_price' => 12.00,
                'credits_per_1k_input' => 0.80,
                'credits_per_1k_output' => 2.50,
                'supports_vision' => true,
            ],
            [
                // Gemini 3 Pro Image — ilustración para paciente (edición de imagen de mastografía).
                // La salida de imagen se cobra por token (~1,120 tokens por imagen, medido el
                // 2026-11-20). Tarifa del proveedor aproximada; créditos editables en el panel.
                'slug' => 'gemini-3-pro-image',
                'model_string' => 'gemini-3-pro-image',
                'display_name' => 'Gemini 3 Pro Image',
                'provider_input_price' => 2.00,
                'provider_output_price' => 120.00,
                'credits_per_1k_input' => 0.75,
                'credits_per_1k_output' => 18.00,
                'supports_vision' => true,
            ],
            [
                // MedGemma 1.5 4B en Vertex (endpoint dedicado del proyecto de Google Cloud configurado). Tarifa aproximada por
                // reporte (~45 créditos); ajustable desde el panel admin de créditos.
                'slug' => 'medgemma-radiology',
                'model_string' => 'medgemma-1.5-4b',
                'display_name' => 'MedGemma 1.5 Radiología (Vertex)',
                'provider_input_price' => 0.0,
                'provider_output_price' => 0.0,
                'credits_per_1k_input' => 5.0,
                'credits_per_1k_output' => 45.0,
                'supports_vision' => true,
            ],
        ];

        foreach ($models as $m) {
            AiModel::updateOrCreate(
                ['slug' => $m['slug']],
                array_merge(['ai_provider_id' => $google->id, 'is_active' => true], $m),
            );
        }

        // Anthropic (Claude) — estructura el dictado en secciones (Opus). Misma key que Exclie.
        $anthropic = AiProvider::updateOrCreate(
            ['slug' => 'anthropic'],
            ['name' => 'Anthropic (Claude)', 'is_active' => true],
        );

        AiModel::updateOrCreate(
            ['slug' => 'claude-opus-estructura'],
            [
                'model_string' => 'claude-opus-5-5',
                'display_name' => 'Claude Opus 5.5 (estructura dictado)',
                'provider_input_price' => 4.00,   // USD / 1M tokens (Opus 5.5; editable en panel)
                'provider_output_price' => 20.00,
                'credits_per_1k_input' => 5.0,
                'credits_per_1k_output' => 25.0,
                'supports_vision' => false,
                'ai_provider_id' => $anthropic->id,
                'is_active' => true,
            ],
        );
    }
}
