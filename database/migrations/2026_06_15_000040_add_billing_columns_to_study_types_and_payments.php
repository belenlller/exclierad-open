<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Columnas de facturación sobre tablas existentes:
 * - study_types.sat_product_key: override de clave ProdServ por servicio (el default vive en `emisores`).
 * - payments.discount_reason_id: motivo de descuento elegido en el cobro (catálogo discount_reasons).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('study_types', function (Blueprint $table) {
            $table->string('sat_product_key', 16)->nullable()->after('name');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('discount_reason_id')->nullable()->after('discount_type')
                ->constrained('discount_reasons')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['discount_reason_id']);
            $table->dropColumn('discount_reason_id');
        });

        Schema::table('study_types', function (Blueprint $table) {
            $table->dropColumn('sat_product_key');
        });
    }
};
