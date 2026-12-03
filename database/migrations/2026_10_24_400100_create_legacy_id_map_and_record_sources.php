<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trazabilidad de varias fuentes de datos de origen (aditiva). Esta versión no trae importador: las
 * tablas y columnas quedan vacías.
 *
 *  - legacy_id_map: cada fila de una fuente → la fila de la app (mismo ID, ID nuevo o unida a una que
 *    ya existía). Una fila por (fuente, tabla de origen, ID original).
 *  - legacy_records.source / legacy_id: fuente e ID original de cada renglón de bitácora de origen.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('legacy_id_map')) {
            Schema::create('legacy_id_map', function (Blueprint $table) {
                $table->id();
                $table->string('source', 20);
                $table->string('entity', 40);
                $table->unsignedBigInteger('legacy_id');
                $table->string('target_table', 40);
                $table->unsignedBigInteger('target_id');
                // mismo_id | remapeado | unido (ya existía en la app: mismo paciente, usuario, catálogo)
                $table->string('how', 20);
                $table->timestamp('created_at')->nullable();
                $table->unique(['source', 'entity', 'legacy_id']);
                $table->index(['target_table', 'target_id']);
            });
        }

        if (! Schema::hasColumn('legacy_records', 'source')) {
            Schema::table('legacy_records', function (Blueprint $table) {
                $table->string('source', 20)->nullable();
                $table->unsignedBigInteger('legacy_id')->nullable();
                $table->index(['source', 'legacy_id']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('legacy_records', 'source')) {
            Schema::table('legacy_records', function (Blueprint $table) {
                $table->dropIndex(['source', 'legacy_id']);
                $table->dropColumn(['source', 'legacy_id']);
            });
        }

        Schema::dropIfExists('legacy_id_map');
    }
};
