<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nodo FHIR R4 (docs/NODO_FHIR.md): clientes servidor a servidor, tokens opacos
 * (solo su hash), consentimientos del paciente para cada cliente, ids opacos de paciente y la bitácora
 * del nodo (append-only). Aditiva: no toca tablas existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fhir_clients', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->string('client_id', 64)->unique();
            $table->string('secret_hash', 255);
            $table->json('allowed_ips')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('fhir_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fhir_client_id')->constrained('fhir_clients')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('scope', 64);
            $table->timestamp('expires_at')->index();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('fhir_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            // Nulo = vale para cualquier cliente del nodo.
            $table->foreignId('fhir_client_id')->nullable()->constrained('fhir_clients')->nullOnDelete();
            $table->string('consent_ref', 128);
            $table->string('source', 32)->default('exclie');
            $table->timestamp('granted_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['patient_id', 'consent_ref']);
            $table->index('consent_ref');
        });

        Schema::create('fhir_patient_refs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->unique()->constrained('patients')->cascadeOnDelete();
            $table->string('ref', 40)->unique();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('fhir_audit_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fhir_client_id')->nullable()->constrained('fhir_clients')->nullOnDelete();
            $table->string('client_name', 120)->nullable();
            $table->string('operation', 32);
            $table->string('resource', 64)->nullable();
            // La bitácora sobrevive al paciente (NOM-004): nullOnDelete, nunca cascade.
            $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->string('consent_ref', 128)->nullable();
            $table->boolean('break_glass')->default(false);
            $table->string('break_glass_reason', 255)->nullable();
            $table->string('actor', 255)->nullable();
            $table->unsignedSmallInteger('status');
            $table->string('ip_address', 45)->nullable();
            $table->json('detail')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['fhir_client_id', 'created_at']);
            $table->index('break_glass');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fhir_audit_log');
        Schema::dropIfExists('fhir_patient_refs');
        Schema::dropIfExists('fhir_consents');
        Schema::dropIfExists('fhir_access_tokens');
        Schema::dropIfExists('fhir_clients');
    }
};
