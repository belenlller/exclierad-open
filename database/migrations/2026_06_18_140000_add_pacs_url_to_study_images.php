<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Import PACS ONLINE (Eva/Eden): un StudyImage puede ser solo un enlace web al visor PACS externo
 * (sin ZIP ni PNG). Se guarda el link y se abre en pestaña nueva (igual que Exclie: índice de
 * referencias, sin descarga automática).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('study_images', function (Blueprint $table) {
            $table->string('pacs_url', 1024)->nullable()->after('zip_path');
        });
    }

    public function down(): void
    {
        Schema::table('study_images', function (Blueprint $table) {
            $table->dropColumn('pacs_url');
        });
    }
};
