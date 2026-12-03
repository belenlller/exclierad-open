<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Datos de caja del cobro:
 *  - invoice_intent: intención de factura capturada en caja. 'PG' (público en general),
 *    'CD' (con datos fiscales) o NULL (ninguna). La forma SAT NO se guarda: la calcula
 *    App\Domain\Billing\Services\PaymentFiscalService a partir de las formas de pago.
 *  - is_drill: cobro de simulacro (capacitación). No cuenta en el corte; se muestra aparte.
 *  - discount_approved_by: Administrador que aprobó un descuento mayor al 10 %. Lo identifica
 *    su PIN; la autorización real es el chequeo de rol en el servidor.
 *
 * Aditiva y nullable/con default: los cobros previos quedan sin intención, sin simulacro y sin
 * aprobador.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('invoice_intent', 2)->nullable()->after('billing_folio');
            $table->boolean('is_drill')->default(false)->after('invoice_intent');
            // El aprobador puede darse de baja; el cobro y su bitácora se quedan.
            $table->foreignId('discount_approved_by')->nullable()->after('discount_reason_id')
                ->constrained('users')->nullOnDelete();
            // El corte agrupa por cajero y fecha de cobro.
            $table->index(['collected_by', 'created_at'], 'payments_collector_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_collector_created_idx');
            $table->dropForeign(['discount_approved_by']);
            $table->dropColumn(['invoice_intent', 'is_drill', 'discount_approved_by']);
        });
    }
};
