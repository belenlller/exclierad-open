<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bloqueos de agenda. Un bloqueo aparta un
     * rango horario sin paciente: equipo en mantenimiento, ausencia, día cerrado.
     * - equipment_id NULL = bloquea TODOS los equipos de la sucursal en el rango;
     *   con valor = solo ese equipo.
     */
    public function up(): void
    {
        Schema::create('agenda_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('equipment_id')->nullable()->constrained('equipment')->cascadeOnDelete();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('reason')->nullable();          // ej. "Mantenimiento TAC"
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['branch_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agenda_blocks');
    }
};
