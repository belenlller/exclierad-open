<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MF-03: la cuenta «Médico referente» (rol DOCTOR, el médico que refiere) se liga
 * a su ficha de médico que envía (`doctors`). Solo ve los estudios que él refirió (studies.doctor_id);
 * sin ficha asignada no ve ninguno. Aditiva: las cuentas existentes quedan sin ficha.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'doctor_id')) {
            return;
        }
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('doctor_id')->nullable()->after('payer_id')->constrained('doctors')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'doctor_id')) {
            return;
        }
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['doctor_id']);
            $table->dropColumn('doctor_id');
        });
    }
};
