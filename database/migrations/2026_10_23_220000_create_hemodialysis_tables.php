<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Módulo de HEMODIÁLISIS (bandera de instancia features.hemodialisis). Aditiva: en una instalación
 * con la bandera apagada las tablas existen y quedan vacías.
 *
 *  - dialysis_stations: sillones o camas (con su máquina), la unidad de capacidad de cada turno.
 *  - dialysis_schedules: esquema recurrente de un paciente (días de la semana + turno + puesto, por
 *    un periodo). Genera sus sesiones; no se edita: se termina y, si hace falta, se crea otro.
 *  - dialysis_sessions: una por estudio. La sesión ES un estudio (AGENDADO → cobro por convenio,
 *    lista de trabajo y reportes como cualquier otro). Guarda fecha y turno vigentes y la fecha
 *    ORIGINAL de la serie (series_date): mover una sesión cambia la primera, nunca la segunda, y
 *    el unique (esquema, series_date) impide que la serie se duplique.
 *  - hemodialysis_notes: nota de sesión (NOM-004) con sus parámetros en columnas tipadas. Dos firmas:
 *    enfermería congela su parte y la médica cierra y sella la nota; corregir = nueva versión
 *    (is_current NULL en la anterior, nunca false).
 *
 * FKs: catálogos y datos clínicos con restrictOnDelete (el expediente no desaparece en cascada);
 * usuarios con nullOnDelete (autoría histórica). La sesión y la nota cuelgan del estudio: viajan con
 * él al unificar expedientes. El esquema tiene patient_id y lo mueve PatientMergeService.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dialysis_stations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('name', 60);                       // «Sillón 1»
            $table->string('kind', 12)->default('sillon');    // sillon / cama
            $table->string('machine', 120)->nullable();       // máquina: marca, modelo o serie
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['branch_id', 'name']);
        });

        Schema::create('dialysis_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('station_id')->nullable()->constrained('dialysis_stations')->restrictOnDelete();
            $table->foreignId('study_type_id')->constrained('study_types')->restrictOnDelete();
            $table->foreignId('payer_id')->constrained('payers')->restrictOnDelete();
            // Nefrólogo asignado (va a studies.radiologist_id, «médico asignado»).
            $table->foreignId('physician_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedTinyInteger('shift');             // 1..n (config/hemodialisis.php)
            $table->string('weekdays', 20);                   // JSON de días ISO: [1,3,5]
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // Terminación anticipada (las sesiones pendientes desde esa fecha se cancelan).
            $table->dateTime('ended_at')->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('end_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['patient_id', 'ends_on']);
        });

        Schema::create('dialysis_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->unique()->constrained('studies')->restrictOnDelete();
            // nullOnDelete: los esquemas no se borran; una sesión suelta no tiene esquema.
            $table->foreignId('dialysis_schedule_id')->nullable()->constrained('dialysis_schedules')->nullOnDelete();
            $table->date('series_date')->nullable();          // fecha original en la serie
            $table->date('session_date');                     // fecha vigente
            $table->unsignedTinyInteger('shift');
            $table->foreignId('station_id')->nullable()->constrained('dialysis_stations')->restrictOnDelete();
            $table->dateTime('moved_at')->nullable();
            $table->foreignId('moved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('move_reason', 255)->nullable();
            $table->timestamps();

            // MySQL 8 y SQLite admiten varios NULL (sesiones sueltas).
            $table->unique(['dialysis_schedule_id', 'series_date']);
            $table->index(['session_date', 'shift']);
            $table->index(['station_id', 'session_date', 'shift']);
        });

        Schema::create('hemodialysis_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->restrictOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->boolean('is_current')->nullable()->default(true);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete(); // último en editar

            // ── Enfermería: acceso vascular y peso ──────────────────────────────────
            $table->string('access_type', 20)->nullable();            // fav / injerto / cvc_tunelizado / cvc_temporal
            $table->string('access_site', 120)->nullable();
            $table->string('access_notes', 255)->nullable();
            $table->decimal('dry_weight_kg', 5, 2)->nullable();       // peso seco
            $table->decimal('previous_post_weight_kg', 5, 2)->nullable(); // peso postdiálisis previo
            $table->decimal('pre_weight_kg', 5, 2)->nullable();
            $table->decimal('post_weight_kg', 5, 2)->nullable();
            $table->decimal('interdialytic_gain_kg', 5, 2)->nullable(); // calculada en el servidor
            // ── Prescripción ────────────────────────────────────────────────────────
            $table->unsignedSmallInteger('prescribed_minutes')->nullable();
            $table->unsignedSmallInteger('qb_ml_min')->nullable();     // flujo sanguíneo
            $table->unsignedSmallInteger('qd_ml_min')->nullable();     // flujo del dializante
            $table->unsignedSmallInteger('uf_goal_ml')->nullable();    // ultrafiltración programada
            $table->decimal('dialysate_temp_c', 3, 1)->nullable();
            $table->decimal('conductivity_ms', 4, 1)->nullable();
            $table->unsignedTinyInteger('bicarbonate_mmol')->nullable();
            $table->string('dialysate', 60)->nullable();               // concentrado ácido (K/Ca)
            $table->string('filter', 80)->nullable();                  // dializador
            $table->unsignedTinyInteger('filter_reuse')->nullable();   // número de reúso
            $table->string('anticoagulation', 12)->nullable();         // hnf / hbpm / sin
            $table->unsignedSmallInteger('heparin_initial_ui')->nullable();
            $table->unsignedSmallInteger('heparin_maintenance_ui')->nullable(); // UI por hora
            $table->unsignedSmallInteger('heparin_prestop_min')->nullable();    // pre-stop
            // ── Pre, intra y post ───────────────────────────────────────────────────
            $table->unsignedSmallInteger('pre_bp_sys')->nullable();
            $table->unsignedSmallInteger('pre_bp_dia')->nullable();
            $table->unsignedSmallInteger('pre_hr')->nullable();
            $table->decimal('pre_temp_c', 3, 1)->nullable();
            $table->unsignedTinyInteger('pre_spo2')->nullable();
            $table->unsignedSmallInteger('capillary_glucose')->nullable();
            $table->string('started_at', 5)->nullable();               // HH:MM
            $table->string('ended_at', 5)->nullable();
            $table->unsignedSmallInteger('actual_minutes')->nullable();
            $table->unsignedSmallInteger('uf_real_ml')->nullable();
            $table->text('intra_controls')->nullable();                // JSON: [{hora, ta_sys, ta_dia, fc, qb, pv, nota}]
            $table->unsignedSmallInteger('post_bp_sys')->nullable();
            $table->unsignedSmallInteger('post_bp_dia')->nullable();
            $table->unsignedSmallInteger('post_hr')->nullable();
            $table->decimal('post_temp_c', 3, 1)->nullable();
            $table->string('incidents', 255)->nullable();              // JSON de claves
            $table->text('incident_notes')->nullable();
            $table->text('nursing_notes')->nullable();
            $table->foreignId('nurse_signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('nurse_signed_at')->nullable();

            // ── Médico ──────────────────────────────────────────────────────────────
            $table->text('medical_evolution')->nullable();
            $table->text('medical_plan')->nullable();
            $table->string('prognosis', 255)->nullable();
            $table->foreignId('physician_signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('physician_signed_at')->nullable();

            $table->string('correction_reason', 255)->nullable();      // por qué nació esta versión
            $table->timestamps();

            $table->unique(['study_id', 'is_current']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hemodialysis_notes');
        Schema::dropIfExists('dialysis_sessions');
        Schema::dropIfExists('dialysis_schedules');
        Schema::dropIfExists('dialysis_stations');
    }
};
