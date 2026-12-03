<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cédula 117, 124, 125 y 120: plantillas y frases en árbol, públicas o privadas del médico, ligadas a
 * códigos (BI-RADS, CIE-10, ACR) y, si son estructuradas, a un formulario. Solo agrega columnas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_templates', function (Blueprint $table) {
            // Ruta de carpeta «Mama/Tamizaje»: el árbol se arma con estas rutas, por usuario.
            $table->string('folder', 191)->nullable()->after('name');
            // plantilla = reporte completo; frase = texto corto que se inserta en el cursor.
            $table->string('kind', 20)->default('plantilla')->after('folder');
            // Plantilla del médico que él mismo publica para todos (sin administrador).
            $table->boolean('is_public')->default(false)->after('scope');
            // [{system: BIRADS|CIE10|ACR, code, description}] que se cargan al aplicarla.
            $table->json('codes')->nullable()->after('impresion');
            $table->unsignedBigInteger('form_definition_id')->nullable()->after('codes');
            $table->index('form_definition_id');
        });
    }

    public function down(): void
    {
        Schema::table('report_templates', function (Blueprint $table) {
            $table->dropIndex(['form_definition_id']);
            $table->dropColumn(['folder', 'kind', 'is_public', 'codes', 'form_definition_id']);
        });
    }
};
