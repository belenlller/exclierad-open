<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Matriz 2, renglón 59: códigos de procedimientos (CIE-9-MC volumen 3 y CIE-10-PCS o la adaptación que use la
 * institución). El catálogo no se incluye en el repositorio: se carga por archivo CSV con la versión que la
 * institución tenga licenciada o publicada (la nota de diseño interna). Tablas:
 *  - `procedure_codes`: catálogo cargado (sistema, código, descripción).
 *  - `study_type_procedure_codes`: códigos por omisión de cada procedimiento del catálogo de estudios.
 *  - `study_procedure_codes`: códigos registrados en cada estudio.
 * Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('procedure_codes')) {
            Schema::create('procedure_codes', function (Blueprint $table) {
                $table->id();
                $table->string('system', 12); // CIE9MC, CIE10PCS
                $table->string('code', 20);
                $table->string('description', 500);
                $table->timestamps();
                $table->unique(['system', 'code']);
            });
        }
        if (! Schema::hasTable('study_type_procedure_codes')) {
            Schema::create('study_type_procedure_codes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('study_type_id')->constrained('study_types')->cascadeOnDelete();
                $table->string('system', 12);
                $table->string('code', 20);
                $table->timestamps();
                $table->unique(['study_type_id', 'system', 'code']);
            });
        }
        if (! Schema::hasTable('study_procedure_codes')) {
            Schema::create('study_procedure_codes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
                $table->string('system', 12);
                $table->string('code', 20);
                $table->string('description', 500)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamps();
                $table->unique(['study_id', 'system', 'code']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('study_procedure_codes');
        Schema::dropIfExists('study_type_procedure_codes');
        Schema::dropIfExists('procedure_codes');
    }
};
