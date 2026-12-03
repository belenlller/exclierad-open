<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notas internas (matriz 2, renglón 22): una nota del estudio marcada como interna solo la ven los
 * médicos radiólogos (médico, médico externo, maestro y residente). Aditiva; las notas existentes
 * quedan visibles para el equipo, como hasta hoy.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('study_collab_notes', 'internal')) {
            Schema::table('study_collab_notes', function (Blueprint $table) {
                $table->boolean('internal')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('study_collab_notes', 'internal')) {
            Schema::table('study_collab_notes', function (Blueprint $table) {
                $table->dropColumn('internal');
            });
        }
    }
};
