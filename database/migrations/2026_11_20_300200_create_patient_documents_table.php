<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Documentos del paciente (matriz 2, renglones 24, 61 y 62). Aditiva.
 *
 * Documentos históricos o digitalizados en HL7 CDA (con o sin PDF anexo), PDF, JPG, PNG, HTML, XML,
 * TXT, DOC y RTF. El original se guarda tal cual (no se altera un documento clínico) en el disco
 * privado, con su huella SHA-256; el visor lo muestra saneado o convertido. source_patient_info
 * guarda los datos demográficos al estilo de XDSDocumentEntry.sourcePatientInfo (PID-3, PID-5,
 * PID-7, PID-8 y PID-11). linked_to_report enlaza un documento de un estudio con su informe.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('patient_documents')) {
            return;
        }
        Schema::create('patient_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('study_id')->nullable()->constrained('studies')->restrictOnDelete();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->string('title', 191);
            $table->string('format', 8); // cda | pdf | jpg | png | html | xml | txt | doc | rtf
            $table->string('mime', 96);
            $table->string('disk', 32);
            $table->string('path', 255);
            $table->unsignedInteger('size_bytes');
            $table->char('sha256', 64);
            $table->string('original_name', 191)->nullable();
            // PDF anexo de un CDA (nonXMLBody), extraído al subir.
            $table->string('attachment_path', 255)->nullable();
            $table->json('source_patient_info')->nullable();
            $table->json('cda_header')->nullable();
            $table->date('document_date')->nullable();
            $table->boolean('linked_to_report')->default(false);
            $table->timestamps();
            $table->index(['patient_id', 'created_at']);
            $table->index('study_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_documents');
    }
};
