<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Branches (Sucursales)
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('address')->nullable();
            $table->timestamps();
        });

        // 2. Modalities (Modalidades)
        Schema::create('modalities', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->nullable();
            $table->timestamps();
        });

        // 3. Payers (Dependencias) - Sin flag COBRO
        Schema::create('payers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        // 4. Study Types (Tiposestudio)
        Schema::create('study_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('modality_id')->constrained('modalities')->restrictOnDelete();
            $table->string('name');
            $table->boolean('is_interpretable')->default(true);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        // 5. Price List (Costosdependencias) - Compuesta UNIQUE (study_type_id, payer_id)
        Schema::create('price_list', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_type_id')->constrained('study_types')->restrictOnDelete();
            $table->foreignId('payer_id')->constrained('payers')->restrictOnDelete();
            $table->decimal('price', 10, 2);
            $table->timestamps();

            $table->unique(['study_type_id', 'payer_id']);
        });

        // 6. Fee Rules (Honorarios reglas)
        Schema::create('fee_rules', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('study_type_id')->nullable()->constrained('study_types')->nullOnDelete();
            $table->foreignId('payer_id')->nullable()->constrained('payers')->nullOnDelete();
            $table->enum('calculation_type', ['percentage', 'fixed']);
            $table->decimal('value', 10, 2);
            $table->enum('applies_to', ['doctor', 'technician']);
            $table->boolean('requires_material')->default(false);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        // 7. Users (Usuarios)
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->integer('role'); // Refers to UserRole Enum (int backed)
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('pin', 4)->nullable()->unique();
            $table->boolean('show_kpis')->default(false);
            $table->boolean('active')->default(true);
            $table->rememberToken();
            $table->timestamps();
        });

        // Helper: Password Reset Tokens
        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        // Helper: Sessions
        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
        Schema::dropIfExists('fee_rules');
        Schema::dropIfExists('price_list');
        Schema::dropIfExists('study_types');
        Schema::dropIfExists('payers');
        Schema::dropIfExists('modalities');
        Schema::dropIfExists('branches');
    }
};
