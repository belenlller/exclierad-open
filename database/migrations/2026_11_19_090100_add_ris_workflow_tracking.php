<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Flujo RIS de la cédula (numerales 80, 86, 88, 89, 98, 100, 105, 108, 113, 114, 116, 118, 135, 137, 140).
 * Todo aditivo: columnas nuevas con valor por omisión o nulas, y tablas nuevas.
 *
 *  - studies: tiempos de la etapa técnica (admitido, en proceso, terminado), diferido, prioridad, grupo de
 *    citas (varias citas o una serie desde la misma ventana) y avance del protocolo.
 *  - patients: paciente no identificado (urgencias), que después se concilia con la unificación existente.
 *  - study_notes: notas por etapa (cita, admisión, ejecución, observación) con autor y hora.
 *  - equipment_study_type: qué tipos de estudio hace cada sala, además de su modalidad.
 *  - study_protocols: protocolo por tipo de estudio (preparación, contraste, consentimiento, pasos).
 *  - user_list_preferences: columnas, orden y filtros guardados de cada usuario por lista.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('studies', 'admitted_at')) {
            Schema::table('studies', function (Blueprint $table) {
                $table->dateTime('admitted_at')->nullable();
                $table->dateTime('exam_started_at')->nullable();
                $table->dateTime('exam_completed_at')->nullable();
                $table->dateTime('deferred_at')->nullable();
                $table->string('deferred_reason', 255)->nullable();
                $table->string('priority', 12)->default('normal');
                $table->string('appointment_group', 36)->nullable();
                $table->unsignedSmallInteger('group_index')->nullable();
                $table->json('protocol_checks')->nullable();
                $table->index('appointment_group');
            });
        }

        if (! Schema::hasColumn('patients', 'is_unidentified')) {
            Schema::table('patients', function (Blueprint $table) {
                $table->boolean('is_unidentified')->default(false);
            });
        }

        if (! Schema::hasTable('study_notes')) {
            Schema::create('study_notes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('study_id')->constrained('studies')->restrictOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                // cita | admision | ejecucion | observacion
                $table->string('stage', 20);
                $table->text('body');
                $table->timestamps();
                $table->index(['study_id', 'stage']);
            });
        }

        if (! Schema::hasTable('equipment_study_type')) {
            Schema::create('equipment_study_type', function (Blueprint $table) {
                $table->id();
                // Configuración de la sala: si se borra la sala o el servicio, la asociación se va con él.
                $table->foreignId('equipment_id')->constrained('equipment')->cascadeOnDelete();
                $table->foreignId('study_type_id')->constrained('study_types')->cascadeOnDelete();
                $table->unique(['equipment_id', 'study_type_id']);
            });
        }

        if (! Schema::hasTable('study_protocols')) {
            Schema::create('study_protocols', function (Blueprint $table) {
                $table->id();
                $table->foreignId('study_type_id')->unique()->constrained('study_types')->restrictOnDelete();
                $table->string('name', 150);
                $table->text('preparation')->nullable();
                $table->text('technique')->nullable();
                $table->boolean('requires_contrast')->default(false);
                $table->string('consent_type', 30)->nullable();
                $table->text('consent_text')->nullable();
                $table->json('steps')->nullable();
                $table->unsignedTinyInteger('label_copies')->default(1);
                $table->boolean('active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('user_list_preferences')) {
            Schema::create('user_list_preferences', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('list_key', 40);
                $table->json('columns')->nullable();
                $table->json('saved_filters')->nullable();
                $table->timestamps();
                $table->unique(['user_id', 'list_key']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_list_preferences');
        Schema::dropIfExists('study_protocols');
        Schema::dropIfExists('equipment_study_type');
        Schema::dropIfExists('study_notes');

        if (Schema::hasColumn('patients', 'is_unidentified')) {
            Schema::table('patients', function (Blueprint $table) {
                $table->dropColumn('is_unidentified');
            });
        }

        if (Schema::hasColumn('studies', 'admitted_at')) {
            Schema::table('studies', function (Blueprint $table) {
                $table->dropIndex(['appointment_group']);
                $table->dropColumn([
                    'admitted_at', 'exam_started_at', 'exam_completed_at', 'deferred_at', 'deferred_reason',
                    'priority', 'appointment_group', 'group_index', 'protocol_checks',
                ]);
            });
        }
    }
};
