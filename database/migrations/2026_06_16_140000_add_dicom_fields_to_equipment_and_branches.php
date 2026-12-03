<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Configuración DICOM / Modality Worklist (MWL) por sitio.
 * - equipment: cada equipo = un nodo DICOM (modalidad) con su AE Title / IP / puerto.
 * - branches: el sitio expone un servidor MWL local (Orthanc) con su AE Title / host / puerto;
 *   los equipos consultan ahí su worklist por C-FIND. Aditivo, sin tocar la agenda existente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equipment', function (Blueprint $table) {
            $table->string('manufacturer')->nullable()->after('code');   // Siemens, Philips, Fujifilm, GE, Shimadzu
            $table->string('model')->nullable()->after('manufacturer');  // Definition 128, FDR Nano, ...
            $table->string('ae_title', 16)->nullable()->after('model');  // AE Title del equipo (máx 16, regla DICOM)
            $table->string('ip_address', 45)->nullable()->after('ae_title');
            $table->unsignedInteger('dicom_port')->default(104)->after('ip_address'); // puerto DICOM (default 104)
            $table->boolean('dicom_enabled')->default(true)->after('dicom_port');      // habla DICOM
            $table->boolean('mwl_enabled')->default(true)->after('dicom_enabled');     // consulta Modality Worklist
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->string('dicom_aet', 16)->nullable()->after('address');   // AE Title del servidor MWL local (Orthanc)
            $table->string('dicom_host', 255)->nullable()->after('dicom_aet'); // host/IP del agente local
            $table->unsignedInteger('dicom_port')->default(104)->after('dicom_host');
            $table->text('dicom_notes')->nullable()->after('dicom_port');
        });
    }

    public function down(): void
    {
        Schema::table('equipment', function (Blueprint $table) {
            $table->dropColumn(['manufacturer', 'model', 'ae_title', 'ip_address', 'dicom_port', 'dicom_enabled', 'mwl_enabled']);
        });
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['dicom_aet', 'dicom_host', 'dicom_port', 'dicom_notes']);
        });
    }
};
