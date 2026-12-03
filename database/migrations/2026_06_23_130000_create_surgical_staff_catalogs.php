<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogos SEPARADOS de personal quirúrgico (NO unificados): cirujanos, anestesiólogos,
 * enfermeras. Alimentan los selects de asignación de AgendaQX y de la nota quirúrgica.
 *
 * Decisión de modelado (CC): esquema uniforme en las 3 tablas para reusar UI/endpoint, pero
 * tablas físicas distintas (separación explícita). `user_id` enlaza OPCIONALMENTE a un usuario
 * del sistema (para quien sí opera el sistema, sin capturar dos veces) — nullOnDelete. `branch_id`
 * nullable (el personal puede ser global o estar adscrito a una unidad) — nullOnDelete para no
 * romper el catálogo si se borra una unidad. `professional_id` = cédula. `active` = baja lógica.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['surgeons', 'anesthesiologists', 'nurses'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->string('name');
                $table->string('professional_id')->nullable(); // cédula profesional
                $table->string('specialty')->nullable();        // especialidad / subespecialidad (cirujanos/anestesiólogos)
                $table->boolean('active')->default(true);
                $table->timestamps();

                $table->index(['branch_id', 'active']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('nurses');
        Schema::dropIfExists('anesthesiologists');
        Schema::dropIfExists('surgeons');
    }
};
