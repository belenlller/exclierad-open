<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hospital Escuela F1 — plantillas de reporte de interpretación (estructura híbrida):
 * globales institucionales + personales por médico. Se cargan en la pestaña Interpretación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->enum('scope', ['global', 'personal'])->default('global');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete(); // dueño si personal
            $table->foreignId('study_type_id')->nullable()->constrained('study_types')->nullOnDelete();
            $table->foreignId('modality_id')->nullable()->constrained('modalities')->nullOnDelete();
            // Estructura híbrida (igual que la interpretación).
            $table->text('tecnica')->nullable();
            $table->longText('body')->nullable();      // hallazgos
            $table->text('impresion')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['scope', 'user_id']);
            $table->index('study_type_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_templates');
    }
};
