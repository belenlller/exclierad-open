<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fin programado de la cita. Nullable: un estudio histórico puede no traerlo;
     * sin valor, la agenda asume 30 min.
     * La duración mínima (15 min) se valida en AgendaController, no en BD.
     */
    public function up(): void
    {
        Schema::table('studies', function (Blueprint $table) {
            $table->dateTime('scheduled_end')->nullable()->after('study_date');
        });
    }

    public function down(): void
    {
        Schema::table('studies', function (Blueprint $table) {
            $table->dropColumn('scheduled_end');
        });
    }
};
