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
        Schema::create('study_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->foreignId('study_type_id')->constrained('study_types')->restrictOnDelete();
            $table->decimal('price', 10, 2);
            $table->decimal('doctor_fee', 10, 2)->default(0.00);
            $table->decimal('technician_fee', 10, 2)->default(0.00);
            $table->decimal('material_cost', 10, 2)->default(0.00);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('study_costs');
    }
};
