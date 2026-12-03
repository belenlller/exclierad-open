<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Emisores de CFDI. Cada emisor = una organización de Facturapi (el centro, cada médico, empresas nuevas).
 * Núcleo multi-emisor: la misma integración factura para todo el ERP. NUNCA se guarda la llave secreta aquí,
 * solo una REFERENCIA al secreto en Secret Manager (`secret_key_ref`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('emisores', function (Blueprint $table) {
            $table->id();
            $table->string('name');                       // "Centro de Imagen Demostración", Dr. X…
            $table->string('rfc', 13)->nullable();
            $table->string('facturapi_organization_id')->nullable();
            $table->string('secret_key_ref')->nullable(); // referencia a Secret Manager, no la llave
            $table->string('default_sat_product_key', 16)->default('85121800'); // diagnóstico por imagen
            $table->string('default_sat_unit_key', 16)->default('E48');         // Unidad de servicio
            $table->string('default_cfdi_use', 8)->default('G03');             // Gastos en general
            $table->string('default_payment_form', 4)->nullable();             // c_FormaPago default
            $table->string('series')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('emisores');
    }
};
