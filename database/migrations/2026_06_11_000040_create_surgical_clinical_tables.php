<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Documentación clínica del procedimiento quirúrgico (multimodal):
     * anestesia (NOM-006), checklist de cirugía segura (OMS/AESP), consentimientos
     * informados (NOM-004 §10) y hoja de enfermería por turno.
     */
    public function up(): void
    {
        Schema::create('anesthesia_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->unique()->constrained('studies')->cascadeOnDelete();
            $table->foreignId('anesthesiologist_id')->nullable()->constrained('users')->nullOnDelete();
            // Valoración pre-anestésica (NOM-006)
            $table->string('asa', 10)->nullable();            // ASA I–VI
            $table->string('mallampati', 10)->nullable();     // I–IV
            $table->decimal('fasting_hours', 4, 1)->nullable();
            $table->text('pre_assessment')->nullable();       // riesgos, plan anestésico
            // Registro transanestésico: eventos [{t, ta, fc, fr, spo2, farmaco, dosis, nota}]
            $table->json('trans_events')->nullable();
            // Post-anestésica: Aldrete {actividad, respiracion, circulacion, conciencia, saturacion}
            $table->json('aldrete')->nullable();
            $table->unsignedTinyInteger('aldrete_total')->nullable();
            $table->boolean('discharge_fit')->nullable();     // apto para egreso (Aldrete >= 9)
            $table->text('post_notes')->nullable();
            $table->dateTime('finalized_at')->nullable();
            $table->timestamps();
        });

        Schema::create('surgical_checklists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->unique()->constrained('studies')->cascadeOnDelete();
            // Cada momento: { items: {clave: {done, by, at}} } — Entrada / Tiempo fuera / Salida
            $table->json('sign_in')->nullable();
            $table->json('time_out')->nullable();
            $table->json('sign_out')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('consent_forms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('study_id')->nullable()->constrained('studies')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // procedimiento / anestesia / fotografia_clinica / transfusion / datos_personales
            $table->string('type', 30);
            $table->longText('content');                      // texto del consentimiento
            $table->string('signature_path')->nullable();     // firma digital (PNG en uploads) opcional
            $table->string('witness')->nullable();
            $table->dateTime('signed_at')->nullable();        // null = pendiente de firma
            $table->timestamps();

            $table->index(['patient_id', 'type']);
        });

        Schema::create('nursing_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->foreignId('nurse_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('shift', 20)->nullable();          // matutino/vespertino/nocturno
            $table->json('vitals')->nullable();               // [{t, ta, fc, fr, temp, spo2}]
            $table->json('meds_administered')->nullable();    // MAR: [{farmaco, dosis, via, hora}]
            $table->json('liquids')->nullable();              // balance {ingresos, egresos}
            $table->json('scales')->nullable();               // {eva, caprini, caidas}
            $table->text('observations')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nursing_records');
        Schema::dropIfExists('consent_forms');
        Schema::dropIfExists('surgical_checklists');
        Schema::dropIfExists('anesthesia_records');
    }
};
