<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ficha de la unidad (sucursal): clave corta, datos de contacto y horario para mostrar, logotipo,
 * cuál es la principal, si está activa y su orden. Aditiva: con una sola unidad la app se comporta
 * igual que antes.
 *
 * La unidad que ya existe (la que creó la instalación, con todos sus datos) se marca como
 * principal solo si es la única y ninguna lo es todavía. No se busca por nombre ni se crea ninguna
 * fila: las unidades reales se dan de alta en Catálogos (los nombres de clientes no van en el código).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->string('code', 8)->nullable()->after('id');            // clave corta (folios, etiquetas)
            $table->string('short_name', 40)->nullable()->after('name');   // pastilla de la barra
            $table->string('phone', 60)->nullable()->after('address');
            $table->string('whatsapp', 20)->nullable()->after('phone');    // E.164 sin «+», para wa.me
            $table->string('schedule_text', 120)->nullable()->after('whatsapp'); // horario para mostrar
            $table->string('logo_path', 255)->nullable()->after('schedule_text'); // relativo a public/
            $table->boolean('is_main')->default(false)->after('logo_path');
            $table->boolean('active')->default(true)->after('is_main');    // se desactiva, no se borra
            $table->unsignedSmallInteger('sort_order')->default(0)->after('active');

            $table->unique('code', 'branches_code_unique');
        });

        if (DB::table('branches')->count() === 1 && ! DB::table('branches')->where('is_main', true)->exists()) {
            DB::table('branches')->update(['is_main' => true]);
            DB::table('branches')->whereNull('code')->update(['code' => 'MAT']);
        }
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropUnique('branches_code_unique');
        });
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['code', 'short_name', 'phone', 'whatsapp', 'schedule_text', 'logo_path', 'is_main', 'active', 'sort_order']);
        });
    }
};
