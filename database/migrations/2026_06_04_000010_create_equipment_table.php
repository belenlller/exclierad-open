<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Catálogo de equipos/salas físicos del centro (el TAC, la RM, el RX, el USG).
     * Es la unidad de capacidad por la que compiten las citas: cada equipo es una
     * columna en la vista por recurso de la agenda. El recurso es la máquina, no el
     * convenio.
     */
    public function up(): void
    {
        Schema::create('equipment', function (Blueprint $table) {
            $table->id();
            // Catálogos: restrict (nunca cascade) — un equipo no borra su sucursal ni su modalidad.
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('modality_id')->constrained('modalities')->restrictOnDelete();
            $table->string('name');                       // ej. "TAC-1", "RM Philips 1.5T"
            $table->string('code')->nullable();           // etiqueta corta para el encabezado de columna
            $table->unsignedTinyInteger('capacity')->default(1); // slots concurrentes (radiología ≈ 1)
            $table->unsignedInteger('sort_order')->default(0);   // orden de columnas en la vista por recurso
            $table->boolean('active')->default(true);     // se desactiva, no se borra
            $table->timestamps();

            // Sin nombres de equipo duplicados dentro de una misma sucursal.
            $table->unique(['branch_id', 'name']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('equipment');
    }
};
