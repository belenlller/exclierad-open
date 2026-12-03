<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Hospital Escuela / Fase 2 — Programa "Residentes Aplicados".
// Inscripción del residente: grado (R1..R4), programa/rotación, maestro tutor y estado.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resident_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            // Grado académico del residente (R1, R2, R3, R4).
            $table->string('grade', 8)->default('R1');
            // Programa / especialidad (ej. "Radiología e Imagen").
            $table->string('program', 120)->default('Residentes Aplicados');
            // Rotación actual (ej. "Tórax", "Neuro", "Guardia").
            $table->string('rotation', 120)->nullable();
            // Maestro tutor asignado.
            $table->foreignId('mentor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('enrolled_at')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['program', 'grade']);
            $table->index('mentor_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resident_profiles');
    }
};
