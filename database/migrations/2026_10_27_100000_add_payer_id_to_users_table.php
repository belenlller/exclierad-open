<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MF-04: la cuenta Dependencia se liga a SU convenio (`payers`). Solo ve los estudios de ese convenio;
 * sin convenio asignado no ve ninguno. Aditiva: las cuentas existentes quedan sin convenio.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'payer_id')) {
            return;
        }
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('payer_id')->nullable()->after('branch_id')->constrained('payers')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'payer_id')) {
            return;
        }
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['payer_id']);
            $table->dropColumn('payer_id');
        });
    }
};
