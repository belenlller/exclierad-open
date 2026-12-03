<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Estudios combinados bajo un mismo informe (matriz 2, renglones 14 y 25). Aditiva.
 *
 * - report_groups: la combinación. El informe se escribe y se firma en el servicio principal
 *   (primary_study_id, primary_study_type_id); dissolved_at marca que se deshizo.
 * - report_group_members: los demás servicios (de otros estudios o de otras modalidades del mismo
 *   paciente). removed_at marca que se separó uno.
 * - interpretations.combined_from_id: al firmar el principal, cada servicio combinado recibe su propia
 *   versión vigente con el mismo texto, ligada al informe del que salió. Así se respeta «una
 *   interpretación vigente por estudio y tipo» y todo lo que lee el informe de un estudio (PDF,
 *   portal, HL7, PACS) sigue funcionando sin saber de combinaciones.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('report_groups')) {
            Schema::create('report_groups', function (Blueprint $table) {
                $table->id();
                $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
                $table->foreignId('primary_study_id')->constrained('studies')->restrictOnDelete();
                $table->foreignId('primary_study_type_id')->constrained('study_types')->restrictOnDelete();
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->timestamp('dissolved_at')->nullable();
                $table->foreignId('dissolved_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamps();
                $table->index(['primary_study_id', 'primary_study_type_id']);
            });
        }
        if (! Schema::hasTable('report_group_members')) {
            Schema::create('report_group_members', function (Blueprint $table) {
                $table->id();
                $table->foreignId('report_group_id')->constrained('report_groups')->restrictOnDelete();
                $table->foreignId('study_id')->constrained('studies')->restrictOnDelete();
                $table->foreignId('study_type_id')->constrained('study_types')->restrictOnDelete();
                $table->foreignId('added_by')->constrained('users')->restrictOnDelete();
                $table->timestamp('removed_at')->nullable();
                $table->foreignId('removed_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamps();
                $table->index(['study_id', 'study_type_id']);
            });
        }
        if (! Schema::hasColumn('interpretations', 'combined_from_id')) {
            Schema::table('interpretations', function (Blueprint $table) {
                $table->foreignId('combined_from_id')->nullable()->constrained('interpretations')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('interpretations', 'combined_from_id')) {
            Schema::table('interpretations', function (Blueprint $table) {
                $table->dropForeign(['combined_from_id']);
                $table->dropColumn('combined_from_id');
            });
        }
        Schema::dropIfExists('report_group_members');
        Schema::dropIfExists('report_groups');
    }
};
