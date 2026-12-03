<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notas clínicas ESTRUCTURADAS (NOM-004): la nota de ingreso/preop/postop guarda sus campos
 * por separado en `structured` (JSON) para reedición, además del `content` compuesto (texto
 * canónico que se sella/imprime). Las evoluciones siguen siendo texto libre (structured = null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinical_notes', function (Blueprint $table) {
            $table->json('structured')->nullable()->after('content');
        });
    }

    public function down(): void
    {
        Schema::table('clinical_notes', function (Blueprint $table) {
            $table->dropColumn('structured');
        });
    }
};
