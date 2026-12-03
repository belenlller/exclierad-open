<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitácora de cambios en cobros: APPEND-ONLY (sin updated_at; el modelo rechaza editar o borrar).
 *
 * Una fila por campo cambiado, con valor anterior y nuevo, quién, cuándo, por qué y si el cobro
 * pertenecía a un corte ya cerrado. Las FKs son nullOnDelete para que la bitácora sobreviva.
 *
 * Aditiva: tabla nueva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_change_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cash_cut_id')->nullable()->constrained('cash_cuts')->nullOnDelete();
            $table->string('field', 60);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->string('reason', 255)->nullable();
            $table->boolean('after_close')->default(false);            // el corte ya estaba cerrado
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['payment_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_change_logs');
    }
};
