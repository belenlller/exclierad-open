<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Matriz 2, renglones 5 y 8: sesión única por usuario y vencimiento de la contraseña.
 *  - `session_token`: marca de la sesión vigente; un inicio de sesión nuevo la cambia y la sesión anterior se
 *    cierra en su siguiente petición (App\Domain\Access\AccessPolicy).
 *  - `password_changed_at`: cuándo se puso la contraseña; con el vencimiento configurado, se pide cambiarla.
 * Aditiva y nula: las cuentas existentes no cambian.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'session_token')) {
                $table->string('session_token', 64)->nullable();
            }
            if (! Schema::hasColumn('users', 'password_changed_at')) {
                $table->timestamp('password_changed_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach (['session_token', 'password_changed_at'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
