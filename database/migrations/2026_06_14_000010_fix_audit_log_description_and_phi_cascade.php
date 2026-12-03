<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Corrige dos defectos de `audit_log` (bitácora append-only que debe SOBREVIVIR
 * al borrado de PHI):
 *  1. Faltaba la columna `description` — el texto legible de la bitácora se descartaba en silencio
 *     en ~20 puntos (notas clínicas, consentimientos, anestesia, cobros POS, inventario, CEYE...).
 *  2. `patient_id` / `study_id` usaban cascadeOnDelete: al borrar un paciente/estudio se borraba su
 *     bitácora. NOM-004 / LFPDPPP exigen que la bitácora sobreviva → nullOnDelete.
 *
 * Migración ADITIVA y no destructiva (no borra datos; solo agrega columna y cambia la regla de
 * borrado de dos FKs ya existentes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_log', function (Blueprint $table) {
            // 1. Columna de descripción legible (nullable: las filas viejas no la tienen).
            if (! Schema::hasColumn('audit_log', 'description')) {
                $table->text('description')->nullable()->after('action');
            }

            // 2. La bitácora debe sobrevivir al borrado del paciente/estudio.
            $table->dropForeign(['patient_id']);
            $table->dropForeign(['study_id']);
        });

        Schema::table('audit_log', function (Blueprint $table) {
            $table->foreign('patient_id')->references('id')->on('patients')->nullOnDelete();
            $table->foreign('study_id')->references('id')->on('studies')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('audit_log', function (Blueprint $table) {
            $table->dropForeign(['patient_id']);
            $table->dropForeign(['study_id']);
        });

        Schema::table('audit_log', function (Blueprint $table) {
            $table->foreign('patient_id')->references('id')->on('patients')->cascadeOnDelete();
            $table->foreign('study_id')->references('id')->on('studies')->cascadeOnDelete();

            if (Schema::hasColumn('audit_log', 'description')) {
                $table->dropColumn('description');
            }
        });
    }
};
