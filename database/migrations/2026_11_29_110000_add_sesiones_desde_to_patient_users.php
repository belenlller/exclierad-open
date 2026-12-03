<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cierre de las demás sesiones de una cuenta del portal (revisión del 29-nov-2026, H2). La primera vez
 * que el dueño comprueba el correo con un código, las sesiones abiertas antes de esa fecha dejan de
 * valer (CierraSesionesAnterioresDelPortal).
 *
 * Aditiva: una columna nueva, nula por omisión. No se toca ningún dato existente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patient_users', function (Blueprint $table) {
            $table->dateTime('sesiones_desde')->nullable()->after('last_login_at');
        });
    }

    public function down(): void
    {
        Schema::table('patient_users', function (Blueprint $table) {
            $table->dropColumn('sesiones_desde');
        });
    }
};
