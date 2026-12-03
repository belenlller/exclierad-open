<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Consolidación del acto quirúrgico (fuente única = surgical_notes / "Notas Qx", NOM-004 §8.8):
 *  - Equipo quirúrgico como FK a los catálogos (hereda de la cirugía de AgendaQX); las columnas de
 *    texto (surgeon/anesthesiologist/assistants) quedan solo para legado.
 *  - Campos §8.4 que faltaban (operación planeada/realizada, plan postoperatorio, pronóstico).
 * Aditivo; no se borra ninguna columna con datos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surgical_notes', function (Blueprint $table) {
            // Equipo quirúrgico por catálogo (hereda de surgeries).
            $table->foreignId('surgeon_id')->nullable()->after('created_by')->constrained('surgeons')->nullOnDelete();
            $table->foreignId('assistant_surgeon_id')->nullable()->after('surgeon_id')->constrained('surgeons')->nullOnDelete();
            $table->foreignId('anesthesiologist_id')->nullable()->after('assistant_surgeon_id')->constrained('anesthesiologists')->nullOnDelete();
            $table->foreignId('instrumentista_id')->nullable()->after('anesthesiologist_id')->constrained('nurses')->nullOnDelete();
            $table->foreignId('circulante_id')->nullable()->after('instrumentista_id')->constrained('nurses')->nullOnDelete();

            // Campos NOM-004 §8.4 faltantes.
            $table->string('operacion_planeada')->nullable()->after('diagnosis_post_op');
            $table->string('operacion_realizada')->nullable()->after('operacion_planeada');
            $table->text('plan_postoperatorio')->nullable()->after('incidents');
            $table->string('pronostico')->nullable()->after('plan_postoperatorio');
        });
    }

    public function down(): void
    {
        Schema::table('surgical_notes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('surgeon_id');
            $table->dropConstrainedForeignId('assistant_surgeon_id');
            $table->dropConstrainedForeignId('anesthesiologist_id');
            $table->dropConstrainedForeignId('instrumentista_id');
            $table->dropConstrainedForeignId('circulante_id');
            $table->dropColumn(['operacion_planeada', 'operacion_realizada', 'plan_postoperatorio', 'pronostico']);
        });
    }
};
