<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Análisis de IA (MedGemma) por estudio: se persiste el TEXTO generado y el estado del
 * proceso (procesando/listo/error) para que (1) nada se pierda y (2) el médico vea cuándo
 * está listo sin quedarse esperando (MedGemma escala desde cero → arranque frío 2-5 min).
 *
 * NOTA: sin foreign keys a nivel BD a propósito. Crear FKs hacia tablas calientes
 * (studies/study_images/users) toma locks de metadatos que, durante un rollout de Cloud Run
 * (la revisión vieja sigue sirviendo), cuelga el CREATE TABLE y revienta el arranque. Las
 * relaciones se modelan en Eloquent (StudyAiAnalysis) y los borrados se manejan en código.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('study_ai_analyses'); // limpia cualquier resto de un intento fallido

        Schema::create('study_ai_analyses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('study_id');
            $table->unsignedBigInteger('study_image_id')->nullable();
            $table->string('feature')->default('apoyo_interpretacion');
            $table->string('model')->nullable();
            $table->string('status')->default('processing'); // processing | ready | error
            $table->longText('result_text')->nullable();
            $table->text('clinical_info')->nullable();
            $table->string('error_message', 1000)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['study_id', 'status']);
            $table->index('study_image_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('study_ai_analyses');
    }
};
