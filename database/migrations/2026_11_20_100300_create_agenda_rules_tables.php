<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Matriz 2, renglones 52 y 54.
 *  - `test_conflict_rules`: reglas de conflicto entre pruebas (exclusión, intervalo mínimo y máximo) y
 *    restricciones por paciente (sexo y edad). Se revisan al agendar (App\Domain\Agenda\ConflictRules).
 *  - `agenda_holidays`: días festivos de toda la instalación o de una unidad; ese día no se agenda.
 *  - `agenda_blocks.modality_id`: bloqueo de todos los equipos de una modalidad (equipo en reparación,
 *    ausencia de técnicos) además del bloqueo por equipo o por unidad que ya existía.
 * Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('test_conflict_rules')) {
            Schema::create('test_conflict_rules', function (Blueprint $table) {
                $table->id();
                $table->string('type', 20); // exclusion, min_interval, max_interval, patient
                $table->foreignId('study_type_id')->constrained('study_types')->restrictOnDelete();
                $table->foreignId('other_study_type_id')->nullable()->constrained('study_types')->restrictOnDelete();
                $table->unsignedInteger('hours')->nullable();
                $table->string('allowed_gender', 1)->nullable(); // F o M
                $table->unsignedSmallInteger('min_age')->nullable();
                $table->unsignedSmallInteger('max_age')->nullable();
                $table->string('message', 255)->nullable();
                $table->boolean('active')->default(true);
                $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamps();
                $table->index(['study_type_id', 'active']);
                $table->index(['other_study_type_id', 'active']);
            });
        }
        if (! Schema::hasTable('agenda_holidays')) {
            Schema::create('agenda_holidays', function (Blueprint $table) {
                $table->id();
                $table->date('date');
                $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
                $table->string('name', 120);
                $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamps();
                $table->index('date');
            });
        }
        if (! Schema::hasColumn('agenda_blocks', 'modality_id')) {
            Schema::table('agenda_blocks', function (Blueprint $table) {
                $table->foreignId('modality_id')->nullable()->constrained('modalities')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('agenda_blocks', 'modality_id')) {
            Schema::table('agenda_blocks', function (Blueprint $table) {
                $table->dropForeign(['modality_id']);
                $table->dropColumn('modality_id');
            });
        }
        Schema::dropIfExists('agenda_holidays');
        Schema::dropIfExists('test_conflict_rules');
    }
};
