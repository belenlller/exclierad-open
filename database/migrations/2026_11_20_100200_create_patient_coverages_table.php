<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Matriz 2, renglones 57 y 58: cobertura del paciente con su credencial (número de afiliación) y el titular del
 * seguro cuando no es el paciente. Sirve para buscar personas por el titular y para leer la credencial del
 * asegurado con un lector de códigos. Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('patient_coverages')) {
            return;
        }
        Schema::create('patient_coverages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('payer_id')->nullable()->constrained('payers')->restrictOnDelete();
            $table->string('member_number', 60)->nullable();
            $table->string('holder_name', 160)->nullable();
            $table->string('holder_relationship', 30)->nullable();
            $table->string('holder_curp', 18)->nullable();
            $table->date('valid_until')->nullable();
            $table->timestamps();
            $table->index('member_number');
            $table->index('holder_name');
            $table->index('holder_curp');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_coverages');
    }
};
