<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pacientes fijados por-usuario (M-006, patrón portable de pacientes fijados).
 *
 * El pin es del USUARIO clínico, no de la organización: cada médico/personal fija los
 * seguimientos que le importan y solo él los ve/gestiona (ownership, sin IDOR sobre el pin).
 *
 * FKs con restrictOnDelete a `users` y `patients`:
 *  - NO se borra en cascada un pin al borrar un usuario/paciente — el borrado debe ser
 *    consciente (primero se desfija), coherente con la higiene de integridad del sistema
 *    (FKs a catálogos con restrict, nunca cascade silencioso).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_pinned_patients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            // Nivel de seguimiento del pin. Verde = seguimiento activo; el matiz de color
            // (Observación / Crítico) se resuelve SIEMPRE server-side (no en el front).
            $table->string('level')->default('observacion'); // observacion | critico
            $table->text('reason')->nullable();               // razón del seguimiento (post-op, control…)
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            // Un usuario no puede fijar dos veces al mismo paciente.
            $table->unique(['user_id', 'patient_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_pinned_patients');
    }
};
