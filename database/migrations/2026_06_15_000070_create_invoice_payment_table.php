<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Qué pagos respaldan cada factura (PUE). Normal: 1 pago (el cobro). Concentradora: los pagos generados
 * al crearla. La verdad del cobro sigue siendo `payments` (Study::isPaid()); esto solo liga factura↔pago.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_payment', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('payment_id')->constrained('payments')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['invoice_id', 'payment_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_payment');
    }
};
