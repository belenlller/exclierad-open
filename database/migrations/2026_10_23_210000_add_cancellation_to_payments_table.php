<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cancelación de un cobro (P1 de caja): el cobro NO se borra, queda marcado.
 *
 *  - cancelled_at / cancelled_by / cancel_reason: cuándo, quién y por qué (motivo obligatorio).
 *  - cancel_authorized_by: supervisor que autorizó (él mismo si es supervisor, o el dueño del PIN).
 *
 * Un cobro cancelado no suma en el corte ni en los reportes y su estudio vuelve a quedar pendiente
 * de pago (Study::payments() solo ve cobros vigentes). Aditiva y nullable: los cobros previos quedan
 * vigentes. Las FKs son nullOnDelete para que la marca sobreviva a la baja del usuario.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 255)->nullable();
            $table->foreignId('cancel_authorized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->index('cancelled_at', 'payments_cancelled_at_idx');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_cancelled_at_idx');
            $table->dropForeign(['cancelled_by']);
            $table->dropForeign(['cancel_authorized_by']);
            $table->dropColumn(['cancelled_at', 'cancelled_by', 'cancel_reason', 'cancel_authorized_by']);
        });
    }
};
