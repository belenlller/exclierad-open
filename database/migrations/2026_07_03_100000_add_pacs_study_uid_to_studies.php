<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * StudyInstanceUID del estudio en el PACS externo (Orthanc del iMac). Vincula el
 * registro RIS con las imágenes DICOM para abrir el visor OHIF embebido (reemplaza OsiriX).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studies', function (Blueprint $table) {
            $table->string('pacs_study_uid', 128)->nullable()->after('id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('studies', function (Blueprint $table) {
            $table->dropColumn('pacs_study_uid');
        });
    }
};
