<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cierres del corte de caja de un cajero en una fecha de cobro.
 *
 * El corte está CERRADO si tiene un cierre vigente (`is_current = true`); si no, está abierto. Al
 * cerrarse (a mano por el cajero o un supervisor, o automático a las 23:59) se guarda la foto de
 * los totales. Un corte cerrado no se edita: los cambios posteriores a sus cobros solo los hace un
 * Administrador y quedan en la bitácora (payment_change_logs).
 *
 * Un supervisor puede REABRIRLO con motivo: el cierre vigente pasa a `is_current = NULL` (nunca
 * false, mismo patrón que interpretations) con quién, cuándo y por qué; el siguiente cierre crea
 * otra fila. El único (user_id, cut_date, is_current) admite varios NULL: el historial se conserva
 * y solo puede haber un cierre vigente, lo que hace idempotente el cierre automático.
 *
 * Aditiva: tabla nueva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_cuts', function (Blueprint $table) {
            $table->id();
            // Cajero dueño del corte. Un usuario con cortes no se borra (se desactiva).
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            // Unidad del cajero al cerrar (catálogo).
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->date('cut_date');                                  // fecha de cobro
            $table->dateTime('closed_at');
            // Quién cerró: NULL = cierre automático del sistema.
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('close_type', 10);                          // manual | auto
            $table->json('totals')->nullable();                        // foto de los totales al cerrar
            // true = cierre vigente; NULL = reabierto (nunca false: el único admite varios NULL).
            $table->boolean('is_current')->nullable()->default(true);
            $table->dateTime('reopened_at')->nullable();
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reopen_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'cut_date', 'is_current'], 'cash_cuts_user_date_current_unique');
            $table->index('cut_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_cuts');
    }
};
