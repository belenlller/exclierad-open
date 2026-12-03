<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo de QUIRÓFANOS (salas de operaciones) por unidad. Recurso de la AgendaQX
 * (separado de los equipos/modalidades de la agenda radiológica). El `status` es el
 * semáforo de sala del control transoperatorio (disponible/en_uso/limpieza/mantenimiento).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operating_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('name');                 // ej. "Quirófano 1"
            $table->string('code')->nullable();     // ej. "QX-1"
            $table->string('status')->default('disponible'); // disponible|en_uso|limpieza|mantenimiento
            $table->string('color', 9)->nullable(); // color del bloque en el calendario
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->string('notes')->nullable();
            $table->timestamps();

            $table->unique(['branch_id', 'name']);
            $table->index(['branch_id', 'active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operating_rooms');
    }
};
