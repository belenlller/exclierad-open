<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unificación de expedientes duplicados (aditiva, MySQL 8 y SQLite).
 *
 * - patient_merges: tabla de ALIAS. Cada renglón activo dice "el expediente source quedó como alias
 *   de target", con quién, cuándo y por qué. Revertir no borra el renglón: lo marca revertido.
 * - patient_merge_items: la lista EXACTA de lo que se movió (tabla + id + de/a). Con ella se revierte.
 * - pacs_relocations: cola de reubicación de estudios DICOM en el PACS (los UIDs no cambian). Desde
 *   aquí no se toca el PACS; el demo solo muestra la cola en estado `pendiente`.
 *
 * Nada se borra: todas las FKs nuevas hacia pacientes, estudios y unificaciones son restrict.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_merges', function (Blueprint $table) {
            $table->id();
            // restrict: un expediente con historia de unificación no se puede borrar.
            $table->foreignId('source_patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('target_patient_id')->constrained('patients')->restrictOnDelete();
            // Alias activo = true; revertido = NULL (mismo patrón que interpretations.is_current, nunca
            // false): el unique admite varios NULL, así un expediente puede acumular unificaciones
            // revertidas pero solo puede ser alias activo de UN expediente a la vez.
            $table->boolean('is_active')->nullable()->default(true);
            $table->string('reason', 500);
            // Puntaje y razones con que se propuso el candidato (evidencia de la decisión).
            $table->unsignedSmallInteger('score')->nullable();
            $table->json('match_reasons')->nullable();
            // Identidad del alias al momento de unificar (nombre, nacimiento, teléfono, CURP).
            $table->json('source_snapshot')->nullable();
            // Conteo por tabla de lo movido (para mostrar sin recorrer los items).
            $table->json('summary')->nullable();
            // nullOnDelete: mismo criterio que audit_log.user_id.
            $table->foreignId('merged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reverted_at')->nullable();
            $table->foreignId('reverted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('revert_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['source_patient_id', 'is_active']);
            $table->index(['target_patient_id', 'is_active']);
        });

        Schema::create('patient_merge_items', function (Blueprint $table) {
            $table->id();
            // restrict: la lista de lo movido es la llave para revertir; no se borra.
            $table->foreignId('patient_merge_id')->constrained('patient_merges')->restrictOnDelete();
            $table->string('table_name', 64);
            $table->unsignedBigInteger('record_id');
            // direct = se reasignó su patient_id · derived = viaja con su estudio, sin cambio propio ·
            // skipped = no se movió (ya existía el mismo vínculo en el expediente final).
            $table->string('mode', 10);
            $table->unsignedBigInteger('from_patient_id');
            $table->unsignedBigInteger('to_patient_id');
            $table->dateTime('reverted_at')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['patient_merge_id', 'table_name']);
        });

        Schema::create('pacs_relocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_merge_id')->constrained('patient_merges')->restrictOnDelete();
            $table->foreignId('study_id')->constrained('studies')->restrictOnDelete();
            // StudyInstanceUID: se reubica en el PACS bajo el expediente final SIN cambiarlo.
            $table->string('study_instance_uid', 128)->nullable();
            $table->unsignedBigInteger('from_patient_id');
            $table->unsignedBigInteger('to_patient_id');
            $table->string('direction', 10)->default('merge');      // merge | revert
            $table->string('status', 20)->default('pendiente');     // pendiente | hecha | cancelada | error
            $table->dateTime('processed_at')->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        // Las FKs se van con su tabla; el orden respeta las dependencias.
        Schema::dropIfExists('pacs_relocations');
        Schema::dropIfExists('patient_merge_items');
        Schema::dropIfExists('patient_merges');
    }
};
