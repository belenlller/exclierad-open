<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Medios (cédula 5, 6 y 47-53): cola de discos, importaciones desde CD/DVD y registro de objetos no DICOM
 * llevados al estándar. Aditiva: no toca tablas existentes. Llaves a pacientes y estudios con
 * restrictOnDelete: los datos clínicos no se borran y estos registros son su rastro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('disc_jobs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            // pendiente → armando → lista (ISO para descargar) | en_robot → grabada; error en cualquier paso.
            $table->string('status', 20)->default('pendiente')->index();
            $table->string('publisher', 20);
            $table->unsignedSmallInteger('copies')->default(1);
            $table->json('pacs_study_ids');
            $table->json('report_study_ids')->nullable();
            $table->string('volume_label', 32)->nullable();
            $table->string('iso_path', 255)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedInteger('instances_count')->nullable();
            $table->unsignedSmallInteger('reports_count')->nullable();
            $table->string('robot_job', 64)->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('media_imports', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            // subiendo → analizada → enviada | error
            $table->string('status', 20)->default('subiendo')->index();
            $table->string('source_label', 120)->nullable();
            $table->unsignedInteger('files_count')->default(0);
            $table->unsignedBigInteger('bytes')->default(0);
            $table->boolean('has_dicomdir')->default(false);
            // Resumen por estudio DICOM (UID, paciente del disco, fecha, modalidades, cantidad). Sin píxeles.
            $table->json('summary')->nullable();
            $table->unsignedInteger('invalid_count')->default(0);
            $table->foreignId('patient_id')->nullable()->constrained('patients')->restrictOnDelete();
            $table->unsignedInteger('sent_count')->nullable();
            $table->unsignedInteger('failed_count')->nullable();
            $table->string('target', 120)->nullable();
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });

        Schema::create('dicom_encapsulations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('study_id')->nullable()->constrained('studies')->restrictOnDelete();
            $table->foreignId('clinical_file_id')->nullable()->constrained('clinical_files')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // expediente | solicitud | informe | integracion
            $table->string('source', 20);
            $table->string('title', 128);
            $table->string('mime', 80);
            $table->string('kind', 10);
            $table->char('sha256', 64);
            $table->unsignedBigInteger('size_bytes');
            $table->string('sop_class_uid', 64);
            $table->string('sop_instance_uid', 64)->unique();
            $table->string('series_instance_uid', 64);
            $table->string('study_instance_uid', 64)->index();
            $table->string('dicom_patient_id', 64);
            $table->string('accession_number', 16)->nullable();
            $table->string('modality', 4);
            // enviado | error
            $table->string('status', 12)->index();
            $table->string('target', 120)->nullable();
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dicom_encapsulations');
        Schema::dropIfExists('media_imports');
        Schema::dropIfExists('disc_jobs');
    }
};
