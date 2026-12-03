<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Qué ampara" cada renglón de un pago mixto: qué servicio de qué estudio cubre esa forma de pago.
 *
 * En un cobro con varias formas de pago, cada forma declara los servicios que ampara (obligatorio,
 * validado en el servidor). Sale en el recibo y en el corte; un mixto sin esto va a "Revisar".
 *
 * Aditiva: tabla nueva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_tender_covers', function (Blueprint $table) {
            $table->id();
            // El renglón es parte del pago: vive y muere con su forma de pago.
            $table->foreignId('payment_tender_id')->constrained('payment_tenders')->cascadeOnDelete();
            // Mismo criterio que payment_study: el vínculo cobro-estudio muere con el estudio.
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            // Catálogo de servicios: nunca se borra un servicio con cobros amparados.
            $table->foreignId('study_type_id')->constrained('study_types')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['payment_tender_id', 'study_id', 'study_type_id'], 'tender_covers_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_tender_covers');
    }
};
