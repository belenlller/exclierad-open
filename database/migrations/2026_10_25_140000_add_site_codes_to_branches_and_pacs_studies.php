<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sede de cada estudio del PACS (aditiva). Nunca se usa InstitutionName (los equipos de una sede llevan
 * rótulos de la otra):
 *  - branches.pacs_codes: códigos de sede que el RIS pone al inicio del AccessionNumber («ABC-12345-6»),
 *    separados por coma. Se capturan en Catálogos → Unidades; mientras NINGUNA unidad tenga códigos, el
 *    ligado se comporta como antes (sin sede).
 *  - equipment.station_name / serial_number: con modalidad, fabricante, modelo y AE Title, identifican al
 *    equipo que hizo un estudio SIN código de sede (se capturan en Catálogos → DICOM / Worklist).
 *  - pacs_studies: el equipo que leyó el ligado (fabricante, modelo, estación, serie y AE de origen), el
 *    equipo del catálogo que coincidió, la unidad asignada y el código leído del Accession.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->string('pacs_codes', 60)->nullable()->after('modules');
        });

        Schema::table('equipment', function (Blueprint $table) {
            $table->string('station_name', 64)->nullable()->after('ae_title'); // StationName (0008,1010)
            $table->string('serial_number', 64)->nullable()->after('station_name'); // DeviceSerialNumber (0018,1000)
        });

        Schema::table('pacs_studies', function (Blueprint $table) {
            $table->string('device_manufacturer', 64)->nullable()->after('accession_number');
            $table->string('device_model', 64)->nullable()->after('device_manufacturer');
            $table->string('station_name', 64)->nullable()->after('device_model');
            $table->string('device_serial', 64)->nullable()->after('station_name');
            $table->string('source_aet', 16)->nullable()->after('device_serial');
            // Catálogos: restrict. Un equipo o una unidad con estudios del PACS no se borran (se desactivan).
            $table->foreignId('equipment_id')->nullable()->after('source_aet')->constrained('equipment')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->after('equipment_id')->constrained('branches')->restrictOnDelete();
            $table->string('site_code', 16)->nullable()->after('branch_id');
            $table->index(['branch_id', 'state']);
        });
    }

    public function down(): void
    {
        // MySQL: el índice (branch_id, state) sostiene la FK de branch_id; primero las FKs, luego el índice.
        Schema::table('pacs_studies', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
            $table->dropForeign(['equipment_id']);
        });
        Schema::table('pacs_studies', function (Blueprint $table) {
            $table->dropIndex(['branch_id', 'state']);
        });
        Schema::table('pacs_studies', function (Blueprint $table) {
            $table->dropColumn(['device_manufacturer', 'device_model', 'station_name', 'device_serial', 'source_aet',
                'equipment_id', 'branch_id', 'site_code']);
        });

        Schema::table('equipment', function (Blueprint $table) {
            $table->dropColumn(['station_name', 'serial_number']);
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn('pacs_codes');
        });
    }
};
