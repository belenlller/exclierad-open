<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Monedero de créditos de IA. A diferencia de Exclie (un monedero por usuario), ExclieRAD usa un
 * MONEDERO GLOBAL POR CLÍNICA: una sola fila con branch_id = NULL. branch_id queda nullable+unique
 * para dejar la puerta abierta a monederos por sucursal en el futuro (MariaDB permite múltiples NULL).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_wallets', function (Blueprint $table) {
            $table->id();
            // NULL = monedero global de la clínica. No-null = monedero de una sucursal (futuro).
            $table->foreignId('branch_id')->nullable()->unique()->constrained('branches')->nullOnDelete();
            $table->decimal('balance', 14, 4)->default(0);       // saldo actual en créditos
            $table->decimal('grace_limit', 14, 4)->default(0);   // tope inferior; <0 permite sobregiro
            $table->timestamps();
        });

        Schema::create('ai_wallet_transactions', function (Blueprint $table) {
            $table->id();
            // El libro mayor del monedero debe conservarse: no borrar un monedero con historial.
            $table->foreignId('ai_wallet_id')->constrained('ai_wallets')->restrictOnDelete();
            // Quién originó el movimiento: en 'usage' el usuario que usó la IA; en 'recharge' el admin.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('type', ['recharge', 'usage', 'refund', 'adjustment', 'bonus']);
            $table->decimal('amount', 14, 4);        // positivo = ingreso, negativo = gasto
            $table->decimal('balance_after', 14, 4); // saldo después del movimiento
            $table->string('description', 255)->nullable();
            $table->nullableMorphs('reference');     // AiUsageLog, AiRecharge, etc.
            $table->timestamps();

            $table->index('type');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_wallet_transactions');
        Schema::dropIfExists('ai_wallets');
    }
};
