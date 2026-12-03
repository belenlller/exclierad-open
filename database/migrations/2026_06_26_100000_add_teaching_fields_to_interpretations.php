<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Hospital Escuela / Fase 2 — Docencia y trazabilidad.
// Distingue la interpretación OFICIAL (firma el médico/maestro, is_current=true, versionada) de la
// de PRÁCTICA del residente (no firma, no entra a la unicidad is_current). Añade la doble
// interpretación: calificación 0-100, nota correctiva del maestro y cronómetro no invasivo.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interpretations', function (Blueprint $table) {
            // 'oficial' = la que vale y se entrega; 'practica' = ejercicio del residente (no firma).
            $table->enum('kind', ['oficial', 'practica'])->default('oficial')->after('diagnoses');
            // Calificación 0-100 que el maestro asigna a la práctica del residente.
            $table->unsignedTinyInteger('grade')->nullable()->after('kind');
            // Nota correctiva / retroalimentación del maestro sobre la práctica.
            $table->text('corrective_note')->nullable()->after('grade');
            // Maestro que revisó/calificó (puede diferir de approved_by).
            $table->foreignId('reviewed_by')->nullable()->after('corrective_note')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            // Cronómetro NO invasivo: segundos acumulados de redacción del borrador.
            $table->unsignedInteger('draft_seconds')->nullable()->after('reviewed_at');
            // Para la doble interpretación: la oficial v2 puede referenciar la práctica que la originó.
            $table->foreignId('practice_source_id')->nullable()->after('draft_seconds')
                ->constrained('interpretations')->nullOnDelete();

            $table->index(['user_id', 'kind']);
            $table->index(['reviewed_by', 'reviewed_at']);
        });
    }

    public function down(): void
    {
        Schema::table('interpretations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropConstrainedForeignId('practice_source_id');
            $table->dropIndex(['user_id', 'kind']);
            $table->dropColumn(['kind', 'grade', 'corrective_note', 'reviewed_at', 'draft_seconds']);
        });
    }
};
