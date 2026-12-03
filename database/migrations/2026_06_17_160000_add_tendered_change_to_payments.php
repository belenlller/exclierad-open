<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Importe recibido (efectivo) y cambio entregado en el cobro POS.
 * Aditivo y nullable: pagos previos (y no-efectivo) quedan en NULL.
 * El cambio se calcula y persiste server-side (verdad del cobro en BD).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->decimal('amount_tendered', 10, 2)->nullable()->after('total');
            $table->decimal('change_given', 10, 2)->nullable()->after('amount_tendered');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['amount_tendered', 'change_given']);
        });
    }
};
