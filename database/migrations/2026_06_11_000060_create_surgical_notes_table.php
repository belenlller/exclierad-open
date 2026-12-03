<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Nota quirúrgica ESTRUCTURADA (patrón Exclie ConsultationSurgicalNote +
     * extras NOM-004 post-op). Una por procedimiento; finalizada = inmutable.
     */
    public function up(): void
    {
        Schema::create('surgical_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->unique()->constrained('studies')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // Equipo quirúrgico (paridad Exclie)
            $table->string('surgeon')->nullable();
            $table->string('anesthesiologist')->nullable();
            $table->string('assistants')->nullable();          // ayudantes/instrumentista/circulante
            // Diagnósticos y procedimiento (paridad Exclie)
            $table->string('diagnosis_pre_op')->nullable();
            $table->string('diagnosis_post_op')->nullable();
            $table->unsignedInteger('surgery_time')->nullable(); // minutos
            $table->text('findings')->nullable();               // hallazgos quirúrgicos
            $table->text('procedure_description')->nullable();
            // Extras NOM-004 §8.8 (no existen en Exclie)
            $table->string('gauze_count', 20)->nullable();      // completo / incompleto
            $table->unsignedInteger('bleeding_ml')->nullable(); // sangrado estimado
            $table->text('pathology_specimens')->nullable();    // piezas a patología
            $table->text('incidents')->nullable();              // incidentes / accidentes
            $table->dateTime('finalized_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('surgical_notes');
    }
};
