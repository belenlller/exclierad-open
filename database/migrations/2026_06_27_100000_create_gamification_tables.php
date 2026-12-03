<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Hospital Escuela / Fase 3 — Gamificación (Residentes Aplicados).
// Catálogo de logros/anti-logros + desbloqueos por usuario + estadísticas agregadas del residente
// (XP, nivel, rachas, promedio). El catálogo es config-driven: cada fila lleva la métrica y el umbral
// que el ResidentStatsService evalúa, así se agregan logros sin tocar código.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('achievements', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->unique();
            $table->string('name', 120);
            $table->string('description', 255);
            // logro = positivo (cuenta al certificado); antilogro = negativo (NO va al certificado).
            $table->enum('kind', ['logro', 'antilogro'])->default('logro');
            $table->string('category', 40)->default('general'); // volumen, calidad, racha, tiempo, especial…
            $table->string('icon', 40)->nullable();             // nombre de icono Lucide
            $table->string('tier', 20)->default('bronce');      // bronce/plata/oro/platino
            $table->unsignedInteger('points')->default(0);      // XP que otorga (los antilogros, 0)
            // Evaluación genérica: stat[metric] <op> threshold. metric 'special' = lógica por key.
            $table->string('metric', 40)->nullable();
            $table->string('op', 4)->default('>=');
            $table->integer('threshold')->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['kind', 'category']);
        });

        Schema::create('user_achievements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('achievement_id')->constrained('achievements')->cascadeOnDelete();
            $table->timestamp('unlocked_at');
            $table->json('meta')->nullable(); // contexto del desbloqueo (valor alcanzado, estudio, etc.)
            $table->timestamps();

            $table->unique(['user_id', 'achievement_id']);
            $table->index('user_id');
        });

        Schema::create('resident_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('practices_count')->default(0);
            $table->unsignedInteger('graded_count')->default(0);
            $table->unsignedInteger('official_count')->default(0); // prácticas que pasaron a oficial corregida
            $table->decimal('grade_avg', 5, 2)->nullable();
            $table->unsignedTinyInteger('best_grade')->nullable();
            $table->unsignedTinyInteger('worst_grade')->nullable();
            $table->unsignedInteger('xp')->default(0);
            $table->unsignedSmallInteger('level')->default(1);
            $table->unsignedInteger('current_streak')->default(0);
            $table->unsignedInteger('longest_streak')->default(0);
            $table->date('last_activity_date')->nullable();
            $table->unsignedInteger('corrections_received')->default(0);
            $table->timestamps();

            $table->index(['xp']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resident_stats');
        Schema::dropIfExists('user_achievements');
        Schema::dropIfExists('achievements');
    }
};
