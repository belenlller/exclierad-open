<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Limpieza de la máquina de estados (acordada con el responsable del producto 2026-06-24):
//  - Campos para CANCELAR un estudio con motivo (quién/cuándo/por qué).
//  - Migrar los estudios heredados EN_ESPERA(7) → AGENDADO(8): "En espera" se elimina del flujo.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studies', function (Blueprint $table) {
            $table->text('cancel_reason')->nullable()->after('notes');
            $table->timestamp('cancelled_at')->nullable()->after('cancel_reason');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')
                ->constrained('users')->nullOnDelete();
        });

        // EN_ESPERA (7) → AGENDADO (8). Un solo UPDATE (rápido aun con muchas filas).
        DB::table('studies')->where('status', 7)->update(['status' => 8]);
    }

    public function down(): void
    {
        Schema::table('studies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['cancel_reason', 'cancelled_at']);
        });
    }
};
