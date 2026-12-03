<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tablas de solo lectura para historial de otro sistema (aditiva). Esta versión no trae importador:
 * las tablas se crean vacías y ninguna parte de la app las escribe.
 *
 *  - legacy_records: bitácora de uso de otro sistema, aparte de audit_log (otro formato). Su texto
 *    puede traer datos de pacientes (PHI); `user_id` sin FK.
 *  - legacy_appointments: citas de otro sistema. En esta app una cita ES un estudio AGENDADO;
 *    `study_id` liga la cita con el estudio cuando lo hay.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('legacy_records')) {
            Schema::create('legacy_records', function (Blueprint $table) {
                $table->unsignedBigInteger('id')->primary();
                $table->dateTime('occurred_at')->nullable()->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('username', 100)->nullable();
                $table->unsignedInteger('action_id')->nullable();
                $table->string('action', 100)->nullable();
                $table->unsignedInteger('module_id')->nullable();
                $table->string('module', 100)->nullable();
                $table->text('description')->nullable();
                $table->dateTime('imported_at')->nullable();
            });
        }

        if (! Schema::hasTable('legacy_appointments')) {
            Schema::create('legacy_appointments', function (Blueprint $table) {
                $table->unsignedBigInteger('id')->primary();
                $table->dateTime('starts_at')->nullable()->index();
                $table->dateTime('ends_at')->nullable();
                // Inicio y fin tal como venían cuando no se pudieron leer como fecha.
                $table->string('raw_start', 255)->nullable();
                $table->string('raw_end', 255)->nullable();
                $table->boolean('all_day')->default(false);
                $table->string('title', 255)->nullable();
                $table->text('description')->nullable();
                $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
                $table->string('patient_name', 255)->nullable();
                $table->string('patient_age', 255)->nullable();
                $table->string('phone_primary', 255)->nullable();
                $table->string('phone_secondary', 255)->nullable();
                $table->foreignId('study_id')->nullable()->constrained('studies')->nullOnDelete();
                $table->foreignId('doctor_id')->nullable()->constrained('doctors')->nullOnDelete();
                $table->string('referring_doctor', 255)->nullable();
                $table->unsignedBigInteger('radiologist_user_id')->nullable();
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->foreignId('payer_id')->nullable()->constrained('payers')->nullOnDelete();
                $table->json('study_type_ids')->nullable();
                $table->string('reserved', 255)->nullable();
                $table->string('color', 255)->nullable();
                $table->dateTime('legacy_created_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_appointments');
        Schema::dropIfExists('legacy_records');
    }
};
