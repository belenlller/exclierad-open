<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paquetes de recarga (catálogo) y recargas realizadas. Como en Exclie: el admin compra créditos
 * (Stripe / manual) y se acreditan al monedero global de la clínica. Precios en MXN.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_recharge_packages', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 50)->unique();
            $table->string('name', 100);
            $table->string('description', 255)->nullable();
            $table->decimal('credits', 14, 4);
            $table->decimal('price_mxn', 10, 2);
            $table->unsignedTinyInteger('discount_percent')->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });

        Schema::create('ai_recharges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete(); // admin que recarga
            $table->foreignId('ai_recharge_package_id')->nullable()->constrained('ai_recharge_packages')->nullOnDelete();
            $table->decimal('credits', 14, 4);
            $table->decimal('amount_mxn', 10, 2)->default(0);
            $table->decimal('amount_usd', 10, 4)->default(0);
            $table->string('payment_method', 50)->nullable();    // stripe, manual, bonus
            $table->string('payment_reference', 255)->nullable(); // payment intent id, etc.
            $table->enum('status', ['pending', 'completed', 'failed', 'refunded'])->default('pending');
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_recharges');
        Schema::dropIfExists('ai_recharge_packages');
    }
};
