<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Matriz 2, renglón 53: región corporal del procedimiento en el mapa anatómico del generador de formularios
 * (`body_map`: cuerpo, mama, pie o mano; `body_marks`: marcas con posición relativa y texto). Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('study_acquisitions', function (Blueprint $table) {
            if (! Schema::hasColumn('study_acquisitions', 'body_map')) {
                $table->string('body_map', 20)->nullable();
            }
            if (! Schema::hasColumn('study_acquisitions', 'body_marks')) {
                $table->json('body_marks')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('study_acquisitions', function (Blueprint $table) {
            foreach (['body_map', 'body_marks'] as $c) {
                if (Schema::hasColumn('study_acquisitions', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
