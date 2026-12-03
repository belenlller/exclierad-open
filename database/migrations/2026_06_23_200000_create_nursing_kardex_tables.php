<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kárdex de Enfermería (formato tipo ISEM): hoja de administración de medicamentos (MAR).
 * Encabezado por estudio (dieta/fórmula; el resto se deriva del expediente) + renglones de
 * medicamentos (fecha, medicamento, dosis, vía, horario, observaciones).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nursing_kardexes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->unique()->constrained('studies')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->string('diet')->nullable();    // Dieta
            $table->string('formula')->nullable(); // Fórmula
            $table->text('notes')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('nursing_kardex_meds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nursing_kardex_id')->constrained('nursing_kardexes')->cascadeOnDelete();
            $table->date('administered_on')->nullable(); // FECHA
            $table->string('medication');                // MEDICAMENTOS
            $table->string('dose')->nullable();          // DOSIS
            $table->string('route')->nullable();         // VÍA
            $table->string('schedule')->nullable();      // HORARIO
            $table->string('observations')->nullable();  // OBSERVACIONES
            $table->boolean('suspended')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('nursing_kardex_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nursing_kardex_meds');
        Schema::dropIfExists('nursing_kardexes');
    }
};
