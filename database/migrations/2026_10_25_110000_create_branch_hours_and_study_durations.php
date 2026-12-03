<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agenda real por unidad y equipo (aditiva):
 *  - branch_hours: horario de atención de cada unidad, una fila por día de la semana (ISO 1 = lunes
 *    … 7 = domingo). Una unidad SIN filas no valida horario (comportamiento de antes); con filas,
 *    un día sin fila es un día que no atiende.
 *  - study_types.duration_minutes: duración típica del estudio para proponer el fin de la cita.
 *    NULL = 30 min (lo de antes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_hours', function (Blueprint $table) {
            $table->id();
            // Catálogo: una unidad con horario no se borra (se desactiva).
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->unsignedTinyInteger('weekday'); // 1 = lunes … 7 = domingo (ISO-8601)
            $table->time('opens_at');
            $table->time('closes_at');
            $table->timestamps();

            $table->unique(['branch_id', 'weekday']);
        });

        Schema::table('study_types', function (Blueprint $table) {
            $table->unsignedSmallInteger('duration_minutes')->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('study_types', function (Blueprint $table) {
            $table->dropColumn('duration_minutes');
        });

        Schema::table('branch_hours', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
            $table->dropUnique(['branch_id', 'weekday']);
        });
        Schema::dropIfExists('branch_hours');
    }
};
