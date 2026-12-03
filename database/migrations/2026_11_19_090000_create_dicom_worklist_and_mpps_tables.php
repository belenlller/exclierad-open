<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modality Worklist y MPPS (docs/DICOM_MWL_MPPS.md). Aditiva: dos tablas nuevas, no toca las existentes.
 *  - dicom_worklist_entries: un procedimiento programado por (estudio, modalidad) con su archivo de
 *    worklist, su AccessionNumber y su StudyInstanceUID. No se borra: al retirarse queda con estado.
 *  - dicom_mpps_steps: cada Modality Performed Procedure Step recibido (N-CREATE / N-SET). Sin nombre
 *    del paciente: solo identificadores y tiempos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dicom_worklist_entries', function (Blueprint $table) {
            $table->id();
            // Derivado del estudio: si el estudio se borra (cita eliminada), su entrada también.
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->string('modality_code', 16);
            $table->string('dicom_modality', 16);
            $table->string('mwl_aet', 16);
            $table->string('station_aets', 255)->nullable();
            $table->string('accession_number', 16)->index();
            $table->string('requested_procedure_id', 16);
            $table->string('sps_id', 16)->unique();
            $table->string('study_instance_uid', 64)->index();
            $table->string('file_name', 128)->nullable();
            $table->char('content_hash', 64)->nullable();
            // scheduled | in_progress | completed | discontinued | removed | error
            $table->string('status', 16)->default('scheduled')->index();
            $table->string('status_reason', 120)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();
            $table->unique(['study_id', 'modality_code']);
        });

        Schema::create('dicom_mpps_steps', function (Blueprint $table) {
            $table->id();
            $table->string('sop_instance_uid', 64)->unique();
            $table->foreignId('study_id')->nullable()->constrained('studies')->nullOnDelete();
            $table->foreignId('worklist_entry_id')->nullable()->constrained('dicom_worklist_entries')->nullOnDelete();
            // IN PROGRESS | COMPLETED | DISCONTINUED
            $table->string('status', 16)->index();
            $table->string('calling_aet', 16)->nullable();
            $table->string('modality', 16)->nullable();
            $table->string('accession_number', 16)->nullable()->index();
            $table->string('sps_id', 16)->nullable();
            $table->string('study_instance_uid', 64)->nullable();
            $table->string('performed_station_aet', 16)->nullable();
            $table->string('procedure_description', 64)->nullable();
            $table->string('discontinuation_reason', 64)->nullable();
            $table->unsignedInteger('series_count')->nullable();
            $table->unsignedInteger('instances_count')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dicom_mpps_steps');
        Schema::dropIfExists('dicom_worklist_entries');
    }
};
