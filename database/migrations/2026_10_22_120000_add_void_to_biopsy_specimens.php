<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Biopsias: ANULAR una muestra registrada por error (aditiva). La muestra nunca se borra: queda
 * marcada con quién, cuándo y por qué; su etiqueta y la hoja de envío lo indican, y deja de contar
 * para el envío, la etapa del caso y el tablero de seguridad. El rastro completo va a audit_log.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('biopsy_specimens', 'voided_at')) {
            return;
        }

        Schema::table('biopsy_specimens', function (Blueprint $table) {
            $table->dateTime('voided_at')->nullable()->after('collected_at');
            $table->foreignId('voided_by')->nullable()->after('voided_at')->constrained('users')->nullOnDelete();
            $table->string('void_reason', 255)->nullable()->after('voided_by');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('biopsy_specimens', 'voided_at')) {
            return;
        }

        Schema::table('biopsy_specimens', function (Blueprint $table) {
            $table->dropConstrainedForeignId('voided_by');
            $table->dropColumn(['voided_at', 'void_reason']);
        });
    }
};
