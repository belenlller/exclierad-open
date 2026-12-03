<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bandeja de posibles duplicados por revisar (aditiva, MySQL 8 y SQLite).
 *
 * Una fila = una pareja de expedientes que alguna fuente propone revisar. Esta versión no trae ninguna
 * fuente ni la bandeja: la tabla se crea vacía y la app no la lee.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_duplicate_reviews', function (Blueprint $table) {
            $table->id();
            // restrict: un expediente con una revisión pendiente o resuelta no se borra.
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('candidate_patient_id')->constrained('patients')->restrictOnDelete();
            // De dónde salió la propuesta (p. ej. <fuente>_homonimo, <fuente>_mismo_id).
            $table->string('origin', 40);
            $table->string('reason', 255);
            // pendiente | unido | descartado
            $table->string('status', 20)->default('pendiente');
            $table->foreignId('patient_merge_id')->nullable()->constrained('patient_merges')->restrictOnDelete();
            // nullOnDelete: mismo criterio que audit_log.user_id y patient_merges.merged_by.
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('resolved_at')->nullable();
            $table->string('resolution_note', 500)->nullable();
            $table->timestamps();

            $table->unique(['patient_id', 'candidate_patient_id']);
            $table->index(['status', 'origin']);
            $table->index('candidate_patient_id');
        });
    }

    public function down(): void
    {
        // Las FKs se van con la tabla.
        Schema::dropIfExists('patient_duplicate_reviews');
    }
};
