<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Punto #3 (Inventarios): existencias por LOTE y CADUCIDAD, opcionalmente por ALMACÉN.
 * Granularidad fina sobre material_stock (que sigue siendo el total por sucursal). Permite
 * inventario por almacén, kardex por lote y alertas de caducidad próxima.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('material_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_id')->constrained('materials')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            $table->string('lot_number')->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('quantity', 12, 2)->default(0);
            $table->timestamps();

            $table->unique(['material_id', 'branch_id', 'warehouse_id', 'lot_number'], 'material_lots_unique');
            $table->index(['expiry_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('material_lots');
    }
};
