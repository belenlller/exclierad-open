<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Folio de nota de venta (recibo imprimible).
 *
 * La "Nota de Venta" lleva un consecutivo GLOBAL (no por sucursal).
 * Aquí lo modelamos como columna propia `receipt_folio` + tabla `folio_sequences`
 * para asignarlo de forma transaccional (lockForUpdate) sin condiciones de carrera.
 *
 * La secuencia arranca en MAX(payments.id) + 1: si ya había pagos con notas
 * impresas por su ID, el folio nuevo continúa la serie sin repetir números ya
 * entregados a pacientes.
 *
 * Migración 100% aditiva: no toca filas existentes (los pagos anteriores quedan
 * con folio NULL y lo reciben bajo demanda al pedir su primer recibo).
 */
return new class extends Migration
{
    /** Ejecuta la migración. */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // Folio consecutivo global de la nota de venta. NULL = aún sin recibo emitido.
            $table->unsignedBigInteger('receipt_folio')->nullable()->unique()->after('total');
        });

        // Tabla genérica de secuencias de folios (extensible a otros consecutivos).
        Schema::create('folio_sequences', function (Blueprint $table) {
            $table->string('name')->primary(); // nombre de la secuencia, ej. 'receipt_note'
            $table->unsignedBigInteger('next_value'); // próximo folio a entregar
            $table->timestamps();
        });

        // Sembrar la secuencia continuando la numeración de los pagos existentes.
        $start = (int) DB::table('payments')->max('id') + 1;
        DB::table('folio_sequences')->insert([
            'name' => 'receipt_note',
            'next_value' => $start,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Revierte la migración. */
    public function down(): void
    {
        Schema::dropIfExists('folio_sequences');

        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['receipt_folio']);
            $table->dropColumn('receipt_folio');
        });
    }
};
