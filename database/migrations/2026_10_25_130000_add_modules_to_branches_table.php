<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Módulos por unidad (App\Enums\BranchModule): lista JSON de los módulos encendidos en la sede.
 * NULL = todos (lo de antes, y lo que siguen teniendo la Matriz y la instancia de hemodiálisis).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->json('modules')->nullable()->after('catalog_restricted');
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn('modules');
        });
    }
};
