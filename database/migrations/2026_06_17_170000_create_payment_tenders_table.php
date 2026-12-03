<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Formas de pago de un cobro: un cobro puede liquidarse
 * con VARIAS formas de pago (ej. $3,000 efectivo + $1,872 tarjeta). Una fila por
 * forma. La suma de los montos = total c/IVA del pago (verdad del cobro en BD).
 *
 * `payments.payment_method` se conserva como la forma DOMINANTE (mayor monto) para
 * compatibilidad y vistas rápidas; el detalle real vive aquí.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_tenders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->string('method', 30); // del enum PaymentMethod (efectivo, debito, credito, cheque, transferencia, …)
            $table->decimal('amount', 10, 2); // monto liquidado con esta forma
            $table->string('card_last4', 4)->nullable();
            $table->string('card_bank', 100)->nullable();
            $table->string('reference', 100)->nullable(); // SPEI / nº de cheque
            $table->timestamps();

            $table->index('payment_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_tenders');
    }
};
