<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ligado de estudios del PACS (Orthanc) con los estudios de la app (`rad:pacs-ligar`).
 *
 * - `pacs_studies`: una fila por estudio de Orthanc, con la foto de sus etiquetas DICOM y el estado del
 *   emparejamiento (ligado, por revisar, sin coincidencia o descartado).
 * - `pacs_study_links`: muchos a muchos. Un estudio de la app puede tener varios StudyInstanceUID y una
 *   sesión DICOM puede cubrir varios servicios del mismo paciente y día.
 * - Índice en `patients.birth_date` para el emparejamiento por nombre y fecha de nacimiento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pacs_studies', function (Blueprint $table) {
            $table->id();
            $table->string('orthanc_id', 64)->unique();
            $table->string('study_instance_uid', 128)->unique();
            // Foto de las etiquetas DICOM (para emparejar sin volver a Orthanc y para la bandeja).
            $table->string('dicom_patient_id', 64)->nullable()->index();
            $table->string('dicom_patient_name', 191)->nullable();
            $table->date('dicom_birth_date')->nullable();
            $table->date('study_date')->nullable()->index();
            $table->string('modalities', 64)->nullable();
            $table->string('description', 191)->nullable();
            $table->string('series_descriptions', 1000)->nullable();
            $table->string('accession_number', 64)->nullable();
            $table->unsignedInteger('series_count')->default(0);
            $table->unsignedInteger('instances_count')->default(0);
            // linked | review | unmatched | ignored
            $table->string('state', 16)->default('unmatched')->index();
            // patient_id | name_dob | name_date | manual
            $table->string('matched_by', 24)->nullable();
            $table->string('match_note', 191)->nullable();
            $table->foreignId('candidate_patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->json('candidate_study_ids')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('pacs_study_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pacs_study_id')->constrained('pacs_studies')->cascadeOnDelete();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->string('matched_by', 24);
            // auto (lo decidió el comando) | confirmed (lo decidió una persona en la bandeja)
            $table->string('status', 16)->default('auto');
            $table->foreignId('linked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['pacs_study_id', 'study_id']);
            $table->index('study_id');
        });

        Schema::table('patients', function (Blueprint $table) {
            $table->index('birth_date', 'patients_birth_date_index');
        });
    }

    public function down(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->dropIndex('patients_birth_date_index');
        });

        Schema::table('pacs_study_links', function (Blueprint $table) {
            $table->dropForeign(['pacs_study_id']);
            $table->dropForeign(['study_id']);
            $table->dropForeign(['linked_by']);
        });
        Schema::dropIfExists('pacs_study_links');

        Schema::table('pacs_studies', function (Blueprint $table) {
            $table->dropForeign(['candidate_patient_id']);
            $table->dropForeign(['reviewed_by']);
        });
        Schema::dropIfExists('pacs_studies');
    }
};
