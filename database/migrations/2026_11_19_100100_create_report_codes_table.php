<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cédula 125 y 142: catálogos de clasificación para el reporte que no son CIE (BI-RADS, ACR y los que
 * cargue el cliente). Tabla aparte para no tocar el enum de medical_catalogs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_codes', function (Blueprint $table) {
            $table->id();
            $table->string('system', 20);          // BIRADS, ACR u otro sistema del cliente
            $table->string('code', 50);
            $table->string('description', 500);
            $table->string('source', 255)->nullable(); // de dónde salió (norma, archivo del cliente)
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['system', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_codes');
    }
};
