<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('material_stock', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_id')->constrained('materials')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->decimal('quantity', 10, 2)->default(0.00);
            $table->timestamps();

            $table->unique(['material_id', 'branch_id']);
        });

        // CHECK vía ALTER solo en motores que lo soportan (MariaDB/MySQL). SQLite no permite
        // ADD CONSTRAINT CHECK por ALTER, así que se omite en staging/demo SQLite.
        if (\Illuminate\Support\Facades\DB::getDriverName() !== 'sqlite') {
            \Illuminate\Support\Facades\DB::statement('ALTER TABLE material_stock ADD CONSTRAINT chk_quantity_positive CHECK (quantity >= 0)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('material_stock');
    }
};
