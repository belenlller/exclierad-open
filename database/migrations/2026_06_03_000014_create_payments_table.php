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
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('collected_by')->constrained('users')->cascadeOnDelete(); // Receptionist user
            $table->enum('payment_method', ['efectivo', 'debito', 'credito', 'cheque']);
            $table->decimal('subtotal', 10, 2);
            $table->decimal('tax', 10, 2); // 16% computed tax (IVA)
            $table->decimal('discount_amount', 10, 2)->default(0.00);
            $table->enum('discount_type', ['pesos', 'percentage'])->default('pesos');
            $table->decimal('total', 10, 2);
            $table->string('billing_folio')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
