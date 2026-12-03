<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kárdex de Enfermería: frecuencia de administración + ministración por turno
 * (matutino / vespertino / nocturno) en cada renglón de medicamento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nursing_kardex_meds', function (Blueprint $table) {
            $table->string('frequency')->nullable()->after('dose'); // p. ej. c/8h, c/12h, DU
            $table->boolean('shift_morning')->default(false)->after('schedule');   // Matutino
            $table->boolean('shift_evening')->default(false)->after('shift_morning'); // Vespertino
            $table->boolean('shift_night')->default(false)->after('shift_evening');   // Nocturno
        });
    }

    public function down(): void
    {
        Schema::table('nursing_kardex_meds', function (Blueprint $table) {
            $table->dropColumn(['frequency', 'shift_morning', 'shift_evening', 'shift_night']);
        });
    }
};
