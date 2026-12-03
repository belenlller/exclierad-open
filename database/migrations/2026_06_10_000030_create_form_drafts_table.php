<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Borradores de formulario (autoguardado transversal — es healthcare: nunca
     * perder captura por cierre de ventana/logout). Un borrador por usuario y
     * formulario (`form_key`, ej. 'agenda.cita', 'interpretacion.532').
     * cascade: el borrador es efímero y pertenece al usuario.
     */
    public function up(): void
    {
        Schema::create('form_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('form_key');
            $table->json('payload');
            $table->timestamps();

            $table->unique(['user_id', 'form_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form_drafts');
    }
};
