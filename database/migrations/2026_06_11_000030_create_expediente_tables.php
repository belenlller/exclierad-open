<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Expediente clínico (multimodal):
     * - patient_allergies / patient_antecedents: antecedentes estructurados.
     * - clinical_notes: notas NOM-004 (historia clínica, evolución, interconsulta,
     *   referencia, ingreso, egreso) con el MISMO patrón de versionado de
     *   interpretations: is_current NULL para versiones viejas (unique con múltiples
     *   NULL en MariaDB), nueva versión al corregir una finalizada — nunca editar.
     * - clinical_files: adjuntos de laboratorio e imagen (PDF/JPG/PNG/DICOM).
     */
    public function up(): void
    {
        Schema::create('patient_allergies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->string('substance');                 // ej. "Ampicilina"
            $table->string('severity')->nullable();      // leve / moderada / grave
            $table->string('reaction')->nullable();      // ej. "urticaria"
            $table->timestamps();
        });

        Schema::create('patient_antecedents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            // heredofamiliar / patologico / no_patologico / quirurgico / ginecoobstetrico
            $table->string('type', 30);
            $table->text('description');
            $table->timestamps();

            $table->index(['patient_id', 'type']);
        });

        Schema::create('clinical_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('study_id')->nullable()->constrained('studies')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete(); // autor
            // historia_clinica / evolucion / interconsulta / referencia_traslado / ingreso / egreso
            $table->string('type', 30);
            $table->longText('content');
            // Grupo lógico de la nota: las versiones de una misma nota comparten note_group.
            $table->uuid('note_group');
            // Versionado NOM-004 (patrón interpretations): vigente true, históricas NULL.
            $table->boolean('is_current')->nullable()->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->dateTime('finalized_at')->nullable(); // finalizada = inmutable
            $table->timestamps();

            $table->index(['patient_id', 'type']);
            $table->unique(['note_group', 'is_current']); // múltiples NULL permitidos (MariaDB)
        });

        Schema::create('clinical_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('study_id')->nullable()->constrained('studies')->nullOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 20);                  // laboratorio / imagen / otro
            $table->string('title');
            $table->string('file_path');                 // ruta en el disco configurado (gcs en prod)
            $table->string('mime')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->timestamps();

            $table->index(['patient_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinical_files');
        Schema::dropIfExists('clinical_notes');
        Schema::dropIfExists('patient_antecedents');
        Schema::dropIfExists('patient_allergies');
    }
};
