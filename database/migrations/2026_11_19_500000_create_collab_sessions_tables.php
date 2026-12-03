<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cédula 55 a 59, 63 y 64: sesiones de colaboración en tiempo real sobre un estudio (docs/COLABORACION.md).
 * Quién la abrió (anfitrión), a quién invitó y cuándo entró cada uno, y los mensajes de texto y de voz con el
 * alcance de la sesión. El estado del visor no se guarda aquí: vive en caché mientras dura la sesión.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collab_sessions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('study_id')->constrained('studies')->restrictOnDelete();
            $table->foreignId('study_image_id')->nullable()->constrained('study_images')->nullOnDelete();
            $table->string('study_instance_uid', 64);
            $table->foreignId('host_user_id')->constrained('users')->restrictOnDelete();
            $table->string('mode', 8)->default('all');      // all | host
            $table->string('status', 8)->default('active'); // active | ended
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['study_id', 'status']);
        });

        Schema::create('collab_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collab_session_id')->constrained('collab_sessions')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('invited_at')->nullable();
            $table->timestamp('first_joined_at')->nullable();
            $table->timestamp('last_joined_at')->nullable();
            $table->timestamp('last_left_at')->nullable();
            $table->unsignedInteger('join_count')->default(0);
            $table->timestamps();
            $table->unique(['collab_session_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('collab_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collab_session_id')->constrained('collab_sessions')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('type', 8); // text | voice
            $table->text('body')->nullable();
            $table->string('audio_path', 191)->nullable();
            $table->string('audio_mime', 40)->nullable();
            $table->unsignedInteger('audio_bytes')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamps();
            $table->index(['collab_session_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collab_messages');
        Schema::dropIfExists('collab_participants');
        Schema::dropIfExists('collab_sessions');
    }
};
