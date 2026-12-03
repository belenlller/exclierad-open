<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CEYE + consumo real de insumos por procedimiento (multimodal):
     * - warehouses: almacenes por sucursal (General, CEYE, Quirófano). El stock
     *   por almacén llega después; hoy el almacén identifica a CEYE como entidad.
     * - sterilization_loads: cargas de esterilización (autoclave, ciclo,
     *   indicadores químico/biológico, estado) + trazabilidad carga→estudio.
     * - study_material_consumptions: consumo REAL de insumos del estudio
     *   (persistencia del tab Insumos; descuenta material_stock de la sucursal).
     */
    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('name');
            $table->string('type', 20)->default('general'); // general / ceye / quirofano
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['branch_id', 'name']);
        });

        Schema::create('sterilization_loads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->string('autoclave')->nullable();      // identificador del equipo
            $table->string('cycle_number')->nullable();
            $table->dateTime('load_date');
            $table->boolean('chemical_indicator')->nullable();   // pasó indicador químico
            $table->boolean('biological_indicator')->nullable(); // pasó indicador biológico
            $table->string('status', 20)->default('pendiente');  // pendiente / conforme / no_conforme
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['warehouse_id', 'load_date']);
        });

        // Trazabilidad: qué carga esterilizó el instrumental usado en qué estudio.
        Schema::create('sterilization_load_study', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sterilization_load_id')->constrained('sterilization_loads')->cascadeOnDelete();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['sterilization_load_id', 'study_id']);
        });

        Schema::create('study_material_consumptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->foreignId('material_id')->constrained('materials')->restrictOnDelete();
            $table->decimal('quantity', 8, 2);
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['study_id', 'material_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('study_material_consumptions');
        Schema::dropIfExists('sterilization_load_study');
        Schema::dropIfExists('sterilization_loads');
        Schema::dropIfExists('warehouses');
    }
};
