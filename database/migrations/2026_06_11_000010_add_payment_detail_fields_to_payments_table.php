<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Detalle de la forma de pago (cuenta, banco y referencia):
     * - card_last4 + card_bank: obligatorios al pagar con tarjeta (débito/crédito).
     * - reference: referencia/SPEI para transferencia o número de cheque.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('card_last4', 4)->nullable()->after('payment_method');
            $table->string('card_bank')->nullable()->after('card_last4');
            $table->string('reference')->nullable()->after('card_bank');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['card_last4', 'card_bank', 'reference']);
        });
    }
};
