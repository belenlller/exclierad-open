<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bug latente: payments.payment_method era enum('efectivo','debito','credito','cheque'), pero el enum
 * PHP App\Enums\PaymentMethod define 7 valores (incluye transferencia, credito_convenio, cortesia).
 * El POS no podía guardar esos métodos. Se cambia a VARCHAR (la validación vive en el enum PHP, fuente
 * única de verdad). No destructivo (ensancha la columna; conserva los valores existentes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('payment_method', 30)->default('efectivo')->change();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->enum('payment_method', ['efectivo', 'debito', 'credito', 'cheque'])->default('efectivo')->change();
        });
    }
};
