<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Correos automáticos al médico remitente con el estatus de sus estudios (matriz 2, renglón 33).
 * Aditiva. Apagado por omisión: se enciende en Informes › Avisos al médico remitente.
 *
 * - doctors.status_emails_opt_out_at: el médico se dio de baja con el enlace del correo.
 * - referrer_status_notices: qué estatus de qué estudio ya se avisó (no se repite).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('doctors', 'status_emails_opt_out_at')) {
            Schema::table('doctors', function (Blueprint $table) {
                $table->timestamp('status_emails_opt_out_at')->nullable();
            });
        }
        if (! Schema::hasTable('referrer_status_notices')) {
            Schema::create('referrer_status_notices', function (Blueprint $table) {
                $table->id();
                $table->foreignId('doctor_id')->constrained('doctors')->restrictOnDelete();
                $table->foreignId('study_id')->constrained('studies')->restrictOnDelete();
                $table->unsignedSmallInteger('status');
                $table->timestamp('sent_at');
                $table->timestamps();
                $table->unique(['study_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('referrer_status_notices');
        if (Schema::hasColumn('doctors', 'status_emails_opt_out_at')) {
            Schema::table('doctors', function (Blueprint $table) {
                $table->dropColumn('status_emails_opt_out_at');
            });
        }
    }
};
