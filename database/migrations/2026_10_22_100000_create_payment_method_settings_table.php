<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo de formas de pago: nombre visible, visibilidad en el selector y orden.
 *
 * Las CLAVES y su clase (caja / banco / no cobrado) viven en App\Enums\PaymentMethod y no se
 * editan. Esta tabla solo permite RENOMBRAR u OCULTAR: no hay borrado porque los cobros ya
 * registrados apuntan a la clave. Sin fila, la forma usa su nombre por defecto y está visible.
 *
 * Aditiva: tabla nueva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_method_settings', function (Blueprint $table) {
            $table->id();
            $table->string('method', 30)->unique();          // clave de App\Enums\PaymentMethod
            $table->string('label', 80);                      // nombre visible (renombrable)
            $table->boolean('active')->default(true);         // false = oculta del selector
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_method_settings');
    }
};
