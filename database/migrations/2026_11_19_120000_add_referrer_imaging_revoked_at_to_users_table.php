<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Numerales 14 y 66 de la cédula: el médico referente abre las imágenes y lee los informes aprobados de
 * los estudios que envió, cuando el centro lo activa (ajuste `referrer_imaging_enabled`, apagado por
 * omisión). Esta columna retira ese acceso a un médico en particular: con fecha, retirado; vacía, lo que
 * diga el centro. Aditiva y nula: las cuentas existentes no cambian.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'referrer_imaging_revoked_at')) {
            return;
        }
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('referrer_imaging_revoked_at')->nullable()->after('doctor_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'referrer_imaging_revoked_at')) {
            return;
        }
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('referrer_imaging_revoked_at');
        });
    }
};
