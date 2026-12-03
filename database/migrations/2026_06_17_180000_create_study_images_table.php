<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Imágenes DICOM de un estudio. Enfoque "simple" (decisión de producto): se sube un ZIP DICOM, se guarda
 * en GCS (GCS_BUCKET) y se derivan PNG de cortes representativos (dcm2pnm/DCMTK) para el visor en
 * el navegador y para alimentar a MedGemma. Una fila por carga (un ZIP).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('study_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->string('modality', 16)->nullable();
            $table->string('disk', 30)->default('local');     // 'gcs' en prod, 'local' en dev
            $table->string('zip_path')->nullable();            // ZIP DICOM original
            $table->json('png_paths')->nullable();             // PNGs derivados (visor + IA)
            $table->unsignedInteger('image_count')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('study_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('study_images');
    }
};
