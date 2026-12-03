<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Punto #2 (Expediente Quirúrgico): RECETAS médicas (portadas del patrón Exclie; el sistema base no las tenía).
 * Versionado NOM-004 (note_group + is_current NULL para históricas + finalized_at inmutable),
 * sellado criptográfico al finalizar (document_seals) y bitácora en audit_log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prescriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('study_id')->nullable()->constrained('studies')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete(); // médico que prescribe
            $table->string('diagnosis')->nullable();
            // Renglones de la receta: [{medication, presentation, dose, route, frequency, duration, quantity, instructions}]
            $table->json('items');
            $table->text('indications')->nullable(); // indicaciones generales / recomendaciones
            // Versionado NOM-004
            $table->uuid('note_group');
            $table->boolean('is_current')->nullable()->default(true); // NULL = histórica (permite múltiples NULL en unique)
            $table->unsignedInteger('version')->default(1);
            $table->dateTime('finalized_at')->nullable(); // finalizada = inmutable
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['patient_id', 'study_id']);
            $table->unique(['note_group', 'is_current']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prescriptions');
    }
};
