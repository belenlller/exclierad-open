<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo de proveedores y modelos de IA con su tarifa.
 * Portado del sistema de créditos de Exclie. el sistema = "hermano menor": misma estructura,
 * monedero global por clínica (ver migración de ai_wallets).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_providers', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 30)->unique();   // google, anthropic
            $table->string('name', 100);             // Google (Gemini / Vertex AI)
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('ai_models', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_provider_id')->constrained('ai_providers')->restrictOnDelete(); // catálogo (§3)
            $table->string('slug', 50)->unique();          // gemini-2.5-flash
            $table->string('model_string', 100);           // id real del modelo en la API
            $table->string('display_name', 100);           // Gemini 2.5 Flash
            // Tarifa del proveedor (USD por 1,000,000 de tokens) — para conocer el costo real.
            $table->decimal('provider_input_price', 10, 4)->default(0);
            $table->decimal('provider_output_price', 10, 4)->default(0);
            // Conversión a créditos internos (créditos por 1,000 tokens).
            $table->decimal('credits_per_1k_input', 10, 4)->default(0);
            $table->decimal('credits_per_1k_output', 10, 4)->default(0);
            $table->boolean('supports_vision')->default(false); // acepta imágenes (multimodal)
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_models');
        Schema::dropIfExists('ai_providers');
    }
};
