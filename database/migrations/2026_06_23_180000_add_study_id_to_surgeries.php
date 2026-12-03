<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conecta la cirugía con la espina `Study`: al agendar en AgendaQX se crea un Study ligado
 * (study_id), de modo que la cirugía fluya a Lista de Trabajo (/main) y a Procedimientos
 * (/interpretations) como cualquier estudio. Antes `surgeries` vivía aislada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surgeries', function (Blueprint $table) {
            $table->foreignId('study_id')->nullable()->after('id')->constrained('studies')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('surgeries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('study_id');
        });
    }
};
