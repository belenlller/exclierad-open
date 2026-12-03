<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Asocia el estudio/cita a un equipo (recurso) de la agenda.
     * - nullable: un estudio histórico puede no traer equipo y una cita puede crearse sin
     *   asignar equipo todavía.
     * - nullOnDelete: si algún día se purga un equipo, los estudios históricos sobreviven
     *   (en la práctica los equipos se desactivan con `active`, no se borran).
     */
    public function up(): void
    {
        Schema::table('studies', function (Blueprint $table) {
            $table->foreignId('equipment_id')
                ->nullable()
                ->after('branch_id')
                ->constrained('equipment')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('studies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('equipment_id');
        });
    }
};
