<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conceptos del CFDI: una línea por estudio facturado. Guarda SNAPSHOTS (descripción, clave SAT, precios)
 * para inmutabilidad fiscal (NOM-004 §5): la factura no cambia aunque luego cambie el catálogo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_study', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('study_id')->constrained('studies')->restrictOnDelete();
            $table->foreignId('study_type_id')->constrained('study_types')->restrictOnDelete();
            $table->string('description');                 // snapshot del nombre del servicio
            $table->string('sat_product_key', 16);        // snapshot ClaveProdServ
            $table->string('sat_unit_key', 16);           // snapshot ClaveUnidad
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_price', 12, 2);         // s/IVA
            $table->decimal('amount', 12, 2);             // s/IVA
            $table->decimal('tax', 12, 2);                // IVA 16%
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_study');
    }
};
