<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Control de vistas por rol y por usuario (3.ª capa de visibilidad, sobre los flags globales).
 *  - role_view_settings: plantilla por rol (default que hereda cada usuario de ese rol).
 *  - user_view_overrides: ajuste fino por usuario (gana sobre la plantilla del rol).
 * Ausencia de fila = "heredar la línea base" (gate por rol actual); nada cambia hasta configurar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('role_view_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('role'); // App\Enums\UserRole value
            $table->string('view_key');
            $table->boolean('enabled');
            $table->timestamps();

            $table->unique(['role', 'view_key']);
        });

        Schema::create('user_view_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('view_key');
            $table->boolean('enabled');
            $table->timestamps();

            $table->unique(['user_id', 'view_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_view_overrides');
        Schema::dropIfExists('role_view_settings');
    }
};
