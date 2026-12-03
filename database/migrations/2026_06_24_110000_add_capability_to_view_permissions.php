<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sube el control de vistas de "solo visibilidad" a CAPACIDADES por vista:
 * ver / crear / editar / eliminar. Las filas previas (visibilidad) pasan a capability='ver'.
 * Idempotente: completa lo que falte sin fallar en lo ya aplicado.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('role_view_settings', 'capability')) {
            Schema::table('role_view_settings', function (Blueprint $table) {
                $table->string('capability', 12)->default('ver')->after('view_key');
            });
            DB::table('role_view_settings')->update(['capability' => 'ver']);
        }
        if (! Schema::hasColumn('user_view_overrides', 'capability')) {
            Schema::table('user_view_overrides', function (Blueprint $table) {
                $table->string('capability', 12)->default('ver')->after('view_key');
            });
            DB::table('user_view_overrides')->update(['capability' => 'ver']);
        }

        // Swap de índices únicos (incluyen ahora la capacidad). Se agrega el NUEVO antes de soltar
        // el viejo: en user_view_overrides el FK de user_id necesita un índice que lo cubra.
        $this->safe(fn () => Schema::table('role_view_settings', fn (Blueprint $t) => $t->unique(['role', 'view_key', 'capability'])));
        $this->safe(fn () => Schema::table('user_view_overrides', fn (Blueprint $t) => $t->unique(['user_id', 'view_key', 'capability'])));
        $this->safe(fn () => Schema::table('role_view_settings', fn (Blueprint $t) => $t->dropUnique('role_view_settings_role_view_key_unique')));
        $this->safe(fn () => Schema::table('user_view_overrides', fn (Blueprint $t) => $t->dropUnique('user_view_overrides_user_id_view_key_unique')));
    }

    private function safe(\Closure $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            // índice ya en el estado deseado (creado/eliminado previamente)
        }
    }

    public function down(): void
    {
        $this->safe(fn () => Schema::table('role_view_settings', fn (Blueprint $t) => $t->dropUnique(['role', 'view_key', 'capability'])));
        $this->safe(fn () => Schema::table('user_view_overrides', fn (Blueprint $t) => $t->dropUnique(['user_id', 'view_key', 'capability'])));
        Schema::table('role_view_settings', fn (Blueprint $t) => $t->dropColumn('capability'));
        Schema::table('user_view_overrides', fn (Blueprint $t) => $t->dropColumn('capability'));
        $this->safe(fn () => Schema::table('role_view_settings', fn (Blueprint $t) => $t->unique(['role', 'view_key'])));
        $this->safe(fn () => Schema::table('user_view_overrides', fn (Blueprint $t) => $t->unique(['user_id', 'view_key'])));
    }
};
