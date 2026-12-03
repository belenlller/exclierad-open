<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitácora de uso de IA: una fila por cada llamada a un modelo (el "resumen de cada vez que usamos IA").
 * Guarda user_id + branch_id para poder reportar el consumo por persona y por sucursal aunque el
 * monedero sea global. Se escribe SIEMPRE, incluso si la llamada falló (is_error = true, sin cobro).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_usage_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            // Catálogo + la bitácora debe sobrevivir (§3, §5): no se puede borrar un modelo con usos.
            $table->foreignId('ai_model_id')->constrained('ai_models')->restrictOnDelete();
            $table->string('feature', 80);                 // captura_id_paciente, dictado_reporte, etc.
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('total_tokens')->storedAs('input_tokens + output_tokens');
            $table->decimal('credits_input', 10, 4)->default(0);
            $table->decimal('credits_output', 10, 4)->default(0);
            $table->decimal('credits_total', 10, 4)->storedAs('credits_input + credits_output');
            $table->decimal('cost_usd', 10, 6)->default(0); // costo real del proveedor
            $table->string('context', 255)->nullable();     // paciente:123, estudio:456, etc.
            $table->unsignedInteger('response_ms')->nullable();
            $table->boolean('is_error')->default(false);
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['branch_id', 'created_at']);
            $table->index(['feature', 'created_at']);
            $table->index(['ai_model_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage_logs');
    }
};
