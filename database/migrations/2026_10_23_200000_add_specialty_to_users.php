<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Firma del reporte (Ley General de Salud: la cédula va en la papelería de quien ejerce): además
 * de la cédula profesional, la especialidad del médico y su cédula de especialidad. Aditiva y
 * nullable: el PDF imprime cada dato solo si existe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'specialty')) {
                $table->string('specialty', 120)->nullable();
            }
            if (! Schema::hasColumn('users', 'specialty_professional_id')) {
                $table->string('specialty_professional_id', 50)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach (['specialty_professional_id', 'specialty'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
