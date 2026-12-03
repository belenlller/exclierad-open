<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Punto #3 (Inventarios): el kardex (material_entries) gana ALMACÉN, LOTE y CADUCIDAD para
 * trazabilidad fina de cada movimiento, sin romper la lógica per-sucursal existente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('material_entries', function (Blueprint $table) {
            $table->foreignId('warehouse_id')->nullable()->after('branch_id')->constrained('warehouses')->nullOnDelete();
            $table->string('lot_number')->nullable()->after('quantity');
            $table->date('expiry_date')->nullable()->after('lot_number');
        });
    }

    public function down(): void
    {
        Schema::table('material_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('warehouse_id');
            $table->dropColumn(['lot_number', 'expiry_date']);
        });
    }
};
