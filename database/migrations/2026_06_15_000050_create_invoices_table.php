<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facturas (CFDI 4.0). Todo PUE (la factura solo se hace cuando ya está pagado). Dos tipos:
 *  - normal: paciente/cliente, solo mes en curso.
 *  - concentradora: dependencia (payer), cualquier periodo; al crearse genera los pagos de los estudios.
 * Documento fiscal: una vez timbrado es INMUTABLE (cancelar = flujo CFDI, nunca editar).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('type')->default('normal');     // normal | concentradora
            $table->foreignId('emisor_id')->constrained('emisores')->restrictOnDelete();
            $table->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $table->foreignId('payer_id')->nullable()->constrained('payers')->nullOnDelete(); // solo concentradora
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();

            $table->string('series')->nullable();
            $table->string('folio')->nullable();
            $table->string('facturapi_invoice_id')->nullable()->index();
            $table->string('uuid', 36)->nullable()->index(); // folio fiscal (al timbrar)
            $table->string('status')->default('draft');      // draft | stamped | canceled | error
            $table->text('last_error')->nullable();

            $table->decimal('subtotal', 12, 2)->default(0);  // s/IVA
            $table->decimal('tax', 12, 2)->default(0);       // IVA 16%
            $table->decimal('total', 12, 2)->default(0);     // c/IVA
            $table->string('currency', 3)->default('MXN');

            $table->string('payment_form', 4)->nullable();   // c_FormaPago (del cobro)
            $table->string('payment_method', 4)->default('PUE'); // c_MetodoPago — siempre PUE
            $table->string('cfdi_use', 8)->nullable();       // c_UsoCFDI

            $table->date('period_start')->nullable();        // concentradora: periodo en descripción
            $table->date('period_end')->nullable();

            $table->string('xml_path')->nullable();
            $table->string('pdf_path')->nullable();
            $table->timestamp('stamped_at')->nullable();
            $table->timestamp('canceled_at')->nullable();
            $table->string('cancellation_reason', 4)->nullable(); // clave SAT de cancelación (01-04)

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};
