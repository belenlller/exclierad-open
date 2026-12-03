<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Clientes = receptores fiscales del CFDI. **Cliente ≠ Paciente**: una factura puede salir a un tercero
 * (esposo, empresa, aseguradora, dependencia). Reutilizables (AXA/IMSS se capturan una vez).
 * - patient_id: si el cliente nació de un paciente (para prellenar).
 * - payer_id: si el cliente es una dependencia ya declarada (catálogo payers).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('legal_name');                 // razón social exacta (SAT)
            $table->string('tax_id', 13)->index();        // RFC
            $table->string('tax_system', 8);              // c_RegimenFiscal
            $table->string('zip', 5);                     // CP fiscal del receptor
            $table->string('email')->nullable();
            $table->string('default_cfdi_use', 8)->default('G03');
            $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->foreignId('payer_id')->nullable()->constrained('payers')->nullOnDelete();
            $table->string('facturapi_customer_id')->nullable(); // cache del cliente en Facturapi
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clients');
    }
};
