<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Procedimientos por unidad (aditiva):
 *  - branches.catalog_restricted: la unidad solo ofrece los servicios de su lista. Por omisión NO
 *    (la unidad ofrece todo el catálogo, como antes).
 *  - branch_study_type: la lista de servicios de cada unidad restringida (estar en la lista = se
 *    ofrece ahí). El precio sigue siendo el del convenio (price_list), igual en todas las unidades.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('catalog_restricted')->default(false)->after('sort_order');
        });

        Schema::create('branch_study_type', function (Blueprint $table) {
            $table->id();
            // Catálogos: restrict (nunca cascade). Un servicio o una unidad con lista no se borran: se desactivan.
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('study_type_id')->constrained('study_types')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['branch_id', 'study_type_id']);
        });
    }

    public function down(): void
    {
        Schema::table('branch_study_type', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
            $table->dropForeign(['study_type_id']);
            $table->dropUnique(['branch_id', 'study_type_id']);
        });
        Schema::dropIfExists('branch_study_type');

        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn('catalog_restricted');
        });
    }
};
