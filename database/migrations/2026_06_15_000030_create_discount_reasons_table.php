<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Motivo de descuento (dropdown gestionable por admin en la pestaña de cobro).
 * Lista inicial: Cortesía, Descuento Familiar Empleado, Cupón, Promoción Marketing, Campaña.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discount_reasons', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discount_reasons');
    }
};
