<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Acceso con USUARIO (aditiva). En el sistema anterior el personal entraba con su nombre de usuario
 * («Usuario ó correo electrónico») y muchos no tienen un correo real: `username` único y `email`
 * opcional. El login acepta cualquiera de los dos (AuthController). Varios NULL no chocan con UNIQUE
 * ni en MySQL ni en SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'username')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('username', 60)->nullable()->after('name');
                $table->unique('username');
            });
        }

        Schema::table('users', fn (Blueprint $table) => $table->string('email', 255)->nullable()->change());
    }

    public function down(): void
    {
        // Volver a exigir correo solo es posible si todas las cuentas tienen uno.
        Schema::table('users', fn (Blueprint $table) => $table->string('email', 255)->nullable(false)->change());

        if (Schema::hasColumn('users', 'username')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropUnique(['username']);
                $table->dropColumn('username');
            });
        }
    }
};
