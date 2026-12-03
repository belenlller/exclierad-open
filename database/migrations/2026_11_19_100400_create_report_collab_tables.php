<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cédula 68, 131 y 52: notas de colaboración por estudio (con autor y hora), reportes personalizados
 * guardados por el usuario y bitácora de envíos del informe al PACS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('study_collab_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->index(['study_id', 'created_at']);
        });

        Schema::create('custom_reports', function (Blueprint $table) {
            $table->id();
            $table->string('name', 191);
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->boolean('is_public')->default(false);
            $table->json('definition'); // {source, columns, filters, group_by}
            $table->timestamps();
        });

        Schema::create('report_pacs_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('interpretation_id')->constrained('interpretations')->restrictOnDelete();
            $table->string('kind', 10);            // PDF | SR
            $table->string('sop_instance_uid', 128)->nullable();
            $table->string('status', 10);          // enviado | error
            $table->text('detail')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('interpretation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_pacs_sends');
        Schema::dropIfExists('custom_reports');
        Schema::dropIfExists('study_collab_notes');
    }
};
