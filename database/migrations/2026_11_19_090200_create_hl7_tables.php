<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Interfaz HL7 v2.x (docs/HL7.md): orígenes y destinos configurados, bitácora de mensajes (entrada y
 * salida, con la cola de reintentos), identificadores del paciente que asigna cada sistema, órdenes
 * recibidas ligadas a su estudio y equivalencias de códigos de servicio. Solo agrega tablas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hl7_endpoints', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            // inbound = origen (nos manda ADT/órdenes); outbound = destino (le mandamos ORU/ORM).
            $table->string('direction', 10);
            $table->boolean('enabled')->default(true);
            $table->string('host', 255)->nullable();
            $table->unsignedInteger('port')->nullable();
            // Aplicación e institución del otro sistema (MSH-3/MSH-4 al recibir; MSH-5/MSH-6 al enviar).
            $table->string('remote_application', 180)->nullable();
            $table->string('remote_facility', 180)->nullable();
            $table->string('allowed_ips', 500)->nullable();
            $table->json('events')->nullable();
            $table->string('hl7_version', 10)->default('2.5.1');
            // Autoridad de sus números de expediente cuando PID-3.4 llega vacío.
            $table->string('assigning_authority', 60)->nullable();
            $table->foreignId('default_branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->foreignId('default_payer_id')->nullable()->constrained('payers')->restrictOnDelete();
            // Usuario a nombre de quien quedan en bitácora las altas, órdenes y unificaciones del origen.
            $table->foreignId('system_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('max_attempts')->default(10);
            $table->unsignedSmallInteger('timeout_seconds')->default(10);
            $table->timestamps();
            $table->index(['direction', 'enabled']);
        });

        Schema::create('hl7_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('endpoint_id')->nullable()->constrained('hl7_endpoints')->restrictOnDelete();
            $table->string('direction', 3); // in | out
            $table->string('message_type', 20)->nullable(); // ADT^A04, ORU^R01…
            $table->string('control_id', 64)->nullable(); // MSH-10
            // in: processed | error | rejected | duplicate. out: pending | acked | error | failed.
            $table->string('status', 12);
            $table->string('ack_code', 2)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->text('last_error')->nullable();
            $table->string('note', 500)->nullable(); // qué hizo (expediente creado, estudio #…)
            $table->longText('payload');
            $table->longText('ack_payload')->nullable();
            $table->foreignId('patient_id')->nullable()->constrained('patients')->restrictOnDelete();
            $table->foreignId('study_id')->nullable()->constrained('studies')->restrictOnDelete();
            $table->string('peer', 64)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->index(['direction', 'status', 'next_attempt_at']);
            $table->index(['endpoint_id', 'control_id']);
        });

        Schema::create('hl7_patient_identifiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
            $table->string('authority', 60);
            $table->string('value', 80);
            $table->string('type', 10)->nullable(); // MR, PI, NI…
            $table->foreignId('endpoint_id')->nullable()->constrained('hl7_endpoints')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['authority', 'value']);
            $table->index('patient_id');
        });

        Schema::create('hl7_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->restrictOnDelete();
            $table->foreignId('endpoint_id')->nullable()->constrained('hl7_endpoints')->restrictOnDelete();
            $table->string('placer_order_number', 80);
            $table->string('placer_group_number', 80)->nullable();
            $table->string('service_code', 80)->nullable();
            $table->string('service_text', 200)->nullable();
            $table->string('last_control', 4)->nullable(); // NW, XO, CA…
            $table->timestamps();
            $table->unique(['endpoint_id', 'placer_order_number']);
            $table->index('study_id');
        });

        Schema::create('hl7_service_codes', function (Blueprint $table) {
            $table->id();
            // NULL = vale para todos los orígenes.
            $table->foreignId('endpoint_id')->nullable()->constrained('hl7_endpoints')->restrictOnDelete();
            $table->string('code', 80);
            $table->string('coding_system', 40)->nullable();
            $table->foreignId('study_type_id')->constrained('study_types')->restrictOnDelete();
            $table->timestamps();
            $table->index(['code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hl7_service_codes');
        Schema::dropIfExists('hl7_orders');
        Schema::dropIfExists('hl7_patient_identifiers');
        Schema::dropIfExists('hl7_messages');
        Schema::dropIfExists('hl7_endpoints');
    }
};
