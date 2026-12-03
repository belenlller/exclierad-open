<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hospital Escuela F1 — catálogo de diagnósticos CIE-10 / CIE-11 (adoptado de Exclie) + personales.
 * Sirve al buscador de diagnósticos ilimitados de las interpretaciones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('medical_catalogs', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->index();
            $table->text('description');
            $table->enum('type', ['CIE10', 'CIE11', 'PERSONAL'])->index();
            // Para PERSONAL: el médico dueño del diagnóstico ad-hoc (null = catálogo oficial).
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['type', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('medical_catalogs');
    }
};
