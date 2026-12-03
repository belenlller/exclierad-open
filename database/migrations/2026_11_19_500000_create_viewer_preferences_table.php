<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Segunda matriz, renglones 19 y 34: disposición del visor y monitor que cada usuario prefiere por modalidad
 * («MG», «CT», «*» para cualquiera). Solo agrega una tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('viewer_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('scope', 8);
            // Protocolo, etapa y rejilla: {protocol_id, stage, rows, columns}.
            $table->json('layout')->nullable();
            // Pantalla elegida (Window Management API): {label, left, top, width, height}.
            $table->json('screen')->nullable();
            // Si el visor aprende solo al cambiar de disposición.
            $table->boolean('learn')->default(true);
            $table->timestamps();
            $table->unique(['user_id', 'scope']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('viewer_preferences');
    }
};
