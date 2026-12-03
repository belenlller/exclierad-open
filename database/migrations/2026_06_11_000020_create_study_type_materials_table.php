<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * BOM de insumos por servicio ("Material necesario + Cantidad necesaria"). Todo servicio (radiológico o quirúrgico)
     * declara qué insumos consume; el tab Insumos de Procedimientos se pre-llena
     * con esta receta y el margen por procedimiento sale de precio − insumos.
     */
    public function up(): void
    {
        Schema::create('study_type_materials', function (Blueprint $table) {
            $table->id();
            // cascade: la receta pertenece al servicio; restrict en material (catálogo).
            $table->foreignId('study_type_id')->constrained('study_types')->cascadeOnDelete();
            $table->foreignId('material_id')->constrained('materials')->restrictOnDelete();
            $table->decimal('quantity', 8, 2)->default(1);
            $table->timestamps();

            $table->unique(['study_type_id', 'material_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('study_type_materials');
    }
};
