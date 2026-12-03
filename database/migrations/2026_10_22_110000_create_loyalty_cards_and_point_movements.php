<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * TARJETA DE CLIENTE FRECUENTE (programa de puntos). Tres cambios, todos ADITIVOS:
 *
 *  1. `loyalty_cards`: UNA tarjeta por paciente (índice único). La tarjeta es de la PERSONA y se
 *     liga por EXPEDIENTE (`patient_id`), nunca por nombre. Lleva la marca de "tarjeta impresa".
 *  2. `loyalty_point_movements`: el estado de cuenta. Cada fila es un movimiento CON SIGNO
 *     (+ gana / + ajuste, − canje / − ajuste); el SALDO es SUM(points), nunca un contador
 *     cacheado. Los movimientos no se borran: se reversan con un movimiento de signo contrario
 *     (`reverses_id`).
 *  3. `study_types.points_percent`: el % vive en el CATÁLOGO, por servicio (default 2, con
 *     backfill de los servicios existentes), editable en Catálogos → Servicios.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_cards', function (Blueprint $table) {
            $table->id();
            // Una por paciente; muere con el expediente (mismo criterio clínico que el resto de PHI).
            $table->foreignId('patient_id')->unique()->constrained('patients')->cascadeOnDelete();
            $table->boolean('active')->default(true);
            $table->date('issued_on')->nullable();
            $table->string('origin', 30)->nullable();                  // caja | tarjetas | ajuste
            $table->dateTime('printed_at')->nullable();                // marca de "tarjeta impresa"
            $table->foreignId('printed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('loyalty_point_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loyalty_card_id')->constrained('loyalty_cards')->cascadeOnDelete();
            $table->string('type', 12);                                // gana | canje | ajuste | reverso
            $table->decimal('points', 12, 2);                          // CON SIGNO: el saldo es SUM(points)
            $table->date('occurred_on')->nullable();
            // El cobro que lo originó. El movimiento sobrevive aunque el cobro desaparezca.
            $table->foreignId('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('concept', 255)->nullable();
            $table->string('origin', 30)->nullable();                  // pos | ajuste | reverso
            $table->string('reference', 40)->nullable();               // folio de nota de venta, etc.
            $table->string('reason', 255)->nullable();                 // motivo (obligatorio en ajustes y reversos)
            $table->foreignId('reverses_id')->nullable()->constrained('loyalty_point_movements')->nullOnDelete();
            $table->timestamps();

            $table->index(['loyalty_card_id', 'id']);
            $table->index('occurred_on');
        });

        Schema::table('study_types', function (Blueprint $table) {
            // % de puntos del servicio (Catálogos → Servicios). 0 = no da puntos.
            $table->decimal('points_percent', 5, 2)->default(2);
        });

        // Backfill explícito: el default solo cubre filas nuevas en algunos motores.
        DB::table('study_types')->update(['points_percent' => 2]);
    }

    public function down(): void
    {
        Schema::table('study_types', fn (Blueprint $table) => $table->dropColumn('points_percent'));
        // Al soltar la tabla se van sus FKs; primero la que apunta a la otra.
        Schema::dropIfExists('loyalty_point_movements');
        Schema::dropIfExists('loyalty_cards');
    }
};
