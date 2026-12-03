<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuentas del paciente (portal). Identidad persistente separada de los canales de
 * contacto (mutables), con vínculos a uno o varios expedientes (self / representante /
 * tutor de menor) y consentimiento. Passwordless-primero: OTP por canal + contraseña
 * OPCIONAL.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Cuenta del paciente: identidad estable. La contraseña es opcional (passwordless).
        Schema::create('patient_users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('password')->nullable();      // opcional (passwordless por defecto)
            $table->rememberToken();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });

        // Canales de contacto (mutables, múltiples). Resuelve el "cambió de número".
        Schema::create('patient_user_channels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_user_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['email', 'phone']);
            $table->string('value');
            $table->timestamp('verified_at')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
            $table->unique(['type', 'value']);           // un canal pertenece a una sola cuenta
        });

        // Vínculo cuenta ↔ expediente. relationship: self | representative | tutor.
        Schema::create('patient_user_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->enum('relationship', ['self', 'representative', 'tutor'])->default('self');
            $table->timestamp('consent_at')->nullable();
            $table->timestamp('revoked_at')->nullable(); // acceso revocado (p. ej. transición a los 18)
            $table->unsignedBigInteger('created_by_user_id')->nullable(); // staff que autorizó, si aplica
            $table->timestamps();
            $table->unique(['patient_user_id', 'patient_id']);
        });

        // Códigos OTP para login/verificación passwordless (por canal).
        Schema::create('patient_login_codes', function (Blueprint $table) {
            $table->id();
            $table->string('channel_type');
            $table->string('channel_value')->index();
            $table->string('code_hash');
            $table->foreignId('patient_user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_login_codes');
        Schema::dropIfExists('patient_user_links');
        Schema::dropIfExists('patient_user_channels');
        Schema::dropIfExists('patient_users');
    }
};
