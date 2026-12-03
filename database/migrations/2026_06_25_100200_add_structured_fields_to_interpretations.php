<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hospital Escuela F1 — interpretación HÍBRIDA: técnica + impresión diagnóstica + diagnósticos CIE
 * ilimitados (json). El campo `text` sigue siendo el cuerpo de hallazgos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interpretations', function (Blueprint $table) {
            $table->text('tecnica')->nullable()->after('text');
            $table->text('impresion')->nullable()->after('tecnica');
            // Diagnósticos seleccionados: [{code_system, code, description, is_primary, medical_catalog_id}]
            $table->json('diagnoses')->nullable()->after('impresion');
        });
    }

    public function down(): void
    {
        Schema::table('interpretations', function (Blueprint $table) {
            $table->dropColumn(['tecnica', 'impresion', 'diagnoses']);
        });
    }
};
