<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cédula 127: doble lectura (mastografía). Cada lectura es la convalidación firmada del diagnóstico de
 * un médico distinto; el reporte no se aprueba hasta que dos concuerdan o un tercero valida a uno.
 * Tabla aparte: la regla de una interpretación vigente por (estudio, tipo) no cambia.
 * Además, `study_types.double_reading` marca qué servicios la exigen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('interpretation_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->restrictOnDelete();
            $table->foreignId('study_type_id')->constrained('study_types')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedTinyInteger('round'); // 1 y 2 = lectores; 3 = tercero que dirime
            $table->string('category', 10);      // categoría BI-RADS (0-6, 4A/4B/4C)
            $table->text('note')->nullable();
            // El tercero dice a cuál de las dos lecturas valida.
            $table->foreignId('validates_reading_id')->nullable()->constrained('interpretation_readings')->restrictOnDelete();
            // Igual que interpretaciones: la reemplazada queda en NULL, nunca en false.
            $table->boolean('is_current')->nullable()->default(true);
            $table->timestamps();
            $table->unique(['study_id', 'study_type_id', 'user_id', 'is_current'], 'readings_one_current_per_reader');
            $table->index(['study_id', 'study_type_id']);
        });

        Schema::table('study_types', function (Blueprint $table) {
            $table->boolean('double_reading')->default(false)->after('is_interventional');
        });
    }

    public function down(): void
    {
        Schema::table('study_types', function (Blueprint $table) {
            $table->dropColumn('double_reading');
        });
        Schema::dropIfExists('interpretation_readings');
    }
};
