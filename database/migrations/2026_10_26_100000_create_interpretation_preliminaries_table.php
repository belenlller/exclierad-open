<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Texto preliminar de interpretación (PA-14, paridad con el «Revisado» del sistema anterior): el técnico o
 * Recepción capturan un texto que el radiólogo usa de base. No es una interpretación: no se aprueba, no
 * tiene versión oficial y nunca sale en el PDF ni en el portal. Uno por (estudio, servicio).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('interpretation_preliminaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->foreignId('study_type_id')->constrained('study_types')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->mediumText('text');
            $table->timestamps();
            $table->unique(['study_id', 'study_type_id'], 'interp_prelim_study_type_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interpretation_preliminaries');
    }
};
