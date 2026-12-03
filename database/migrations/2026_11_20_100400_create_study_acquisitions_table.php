<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Matriz 2, renglones 47 y 48: documentación de la adquisición del estudio (tensión del tubo, dosis incidente y
 * en piel, producto dosis-área, CTDIvol y DLP, filtro, foco, localización, bobinas, secuencias y ponderación de
 * RM, transductor y sedación), las mediciones que manda la modalidad (DICOM SR) y los insumos que informa el MPPS.
 * Una fila por estudio; `source` dice si vino a mano, de las cabeceras DICOM o del MPPS. Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('study_acquisitions')) {
            return;
        }
        Schema::create('study_acquisitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->unique()->constrained('studies')->cascadeOnDelete();
            $table->string('kvp', 20)->nullable();
            $table->string('tube_current_ma', 20)->nullable();
            $table->string('exposure_mas', 20)->nullable();
            $table->string('entrance_dose_mgy', 20)->nullable();
            $table->string('skin_dose_mgy', 20)->nullable();
            $table->string('dap', 30)->nullable();
            $table->string('ctdivol_mgy', 20)->nullable();
            $table->string('dlp_mgycm', 20)->nullable();
            $table->string('fluoro_time_s', 20)->nullable();
            $table->string('filter', 60)->nullable();
            $table->string('focal_spot', 20)->nullable();
            $table->string('body_part', 120)->nullable();
            $table->string('mr_coils', 255)->nullable();
            $table->string('mr_sequences', 500)->nullable();
            $table->string('mr_weighting', 120)->nullable();
            $table->string('transducer', 120)->nullable();
            $table->string('sedation', 255)->nullable();
            $table->text('notes')->nullable();
            $table->json('measurements')->nullable();
            $table->json('supplies')->nullable();
            $table->string('source', 20)->default('manual');
            $table->timestamp('imported_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('study_acquisitions');
    }
};
