<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Matriz 2, renglones 12 y 15.
 *  - `study_presences`: quién tiene abierto un estudio y dónde (interpretación, sala), con su último latido. Solo
 *    avisa; no bloquea a nadie. Una fila por (estudio, usuario, contexto).
 *  - `study_access_grants`: acceso temporal a un estudio para otra cuenta, con vencimiento y revocación. Solo
 *    agrega visibilidad (StudyPolicy::view e imágenes); nunca permite editar ni firmar. Altas y bajas en audit_log.
 * Aditiva: no toca tablas existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('study_presences')) {
            Schema::create('study_presences', function (Blueprint $table) {
                $table->id();
                $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('context', 30);
                $table->timestamp('opened_at');
                $table->timestamp('last_seen_at');
                $table->unique(['study_id', 'user_id', 'context']);
                $table->index(['study_id', 'last_seen_at']);
            });
        }

        if (! Schema::hasTable('study_access_grants')) {
            Schema::create('study_access_grants', function (Blueprint $table) {
                $table->id();
                $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('granted_by')->constrained('users')->restrictOnDelete();
                $table->string('reason', 255)->nullable();
                $table->timestamp('expires_at');
                $table->timestamp('revoked_at')->nullable();
                $table->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamps();
                $table->index(['user_id', 'expires_at']);
                $table->index(['study_id', 'user_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('study_access_grants');
        Schema::dropIfExists('study_presences');
    }
};
