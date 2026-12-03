<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Datos de la empresa": datos fiscales completos del emisor visibles/editables en el sistema
 * (razón social, régimen, domicilio fiscal, contacto, logo) — para no depender de captura manual.
 * La identidad fiscal autoritativa sigue viniendo del CSD/Facturapi; esto es el espejo administrable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('emisores', function (Blueprint $table) {
            $table->string('razon_social')->nullable()->after('rfc');
            $table->string('regimen_fiscal', 5)->nullable()->after('razon_social'); // c_RegimenFiscal SAT
            $table->string('codigo_postal', 5)->nullable()->after('regimen_fiscal'); // domicilio fiscal (CP)
            $table->string('calle')->nullable()->after('codigo_postal');
            $table->string('num_ext', 30)->nullable()->after('calle');
            $table->string('num_int', 30)->nullable()->after('num_ext');
            $table->string('colonia')->nullable()->after('num_int');
            $table->string('municipio')->nullable()->after('colonia');
            $table->string('estado')->nullable()->after('municipio');
            $table->string('pais', 60)->default('MEX')->after('estado');
            $table->string('email')->nullable()->after('pais');
            $table->string('telefono', 30)->nullable()->after('email');
            $table->string('logo_path')->nullable()->after('telefono');
        });
    }

    public function down(): void
    {
        Schema::table('emisores', function (Blueprint $table) {
            $table->dropColumn([
                'razon_social', 'regimen_fiscal', 'codigo_postal', 'calle', 'num_ext', 'num_int',
                'colonia', 'municipio', 'estado', 'pais', 'email', 'telefono', 'logo_path',
            ]);
        });
    }
};
