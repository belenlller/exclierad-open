<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marca de CUENTA DE DEMOSTRACIÓN (aditiva). Las cuentas demo las siembra DemoUsersSeeder y son las
 * únicas que ofrece el acceso rápido del login (POST /demo-login). Cuando la base se declara en vivo
 * (ajuste `clinic_live`), una cuenta con is_demo = true ya no puede entrar ni con contraseña.
 * Las cuentas no se borran: solo se bloquean. Por defecto false: ninguna cuenta existente es demo.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'is_demo')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_demo')->default(false)->after('active');
            $table->index('is_demo');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'is_demo')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['is_demo']);
            $table->dropColumn('is_demo');
        });
    }
};
