<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Columnas de trazabilidad para datos de origen (aditiva, todo nullable). Esta versión no trae
 * importador: quedan vacías salvo que una instalación las llene.
 *
 *  - legacy_id: el ID de origen donde la tabla destino no puede conservarlo como clave.
 *  - legacy_data: datos de origen sin columna equivalente. Solo lectura; oculto en la serialización
 *    (App\Models\Concerns\HasLegacyData).
 *  - clinical_files.disk: disco del adjunto (NULL = filesystems.uploads_disk).
 *  - study_types.preparation: indicaciones de preparación del estudio.
 */
return new class extends Migration
{
    /** Tablas que reciben legacy_data. */
    private const DATA_TABLES = ['patients', 'studies', 'interpretations', 'payments', 'users', 'doctors', 'study_types'];

    /** Tablas que reciben legacy_id. */
    private const ID_TABLES = ['payers', 'report_templates', 'clinical_files'];

    public function up(): void
    {
        foreach (self::DATA_TABLES as $name) {
            if (! Schema::hasColumn($name, 'legacy_data')) {
                Schema::table($name, fn (Blueprint $table) => $table->json('legacy_data')->nullable());
            }
        }

        foreach (self::ID_TABLES as $name) {
            if (! Schema::hasColumn($name, 'legacy_id')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->unsignedBigInteger('legacy_id')->nullable();
                    $table->index('legacy_id');
                });
            }
        }

        if (! Schema::hasColumn('clinical_files', 'disk')) {
            Schema::table('clinical_files', fn (Blueprint $table) => $table->string('disk', 50)->nullable());
        }

        if (! Schema::hasColumn('study_types', 'preparation')) {
            Schema::table('study_types', fn (Blueprint $table) => $table->text('preparation')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('study_types', 'preparation')) {
            Schema::table('study_types', fn (Blueprint $table) => $table->dropColumn('preparation'));
        }

        if (Schema::hasColumn('clinical_files', 'disk')) {
            Schema::table('clinical_files', fn (Blueprint $table) => $table->dropColumn('disk'));
        }

        foreach (self::ID_TABLES as $name) {
            if (Schema::hasColumn($name, 'legacy_id')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->dropIndex(['legacy_id']);
                    $table->dropColumn('legacy_id');
                });
            }
        }

        foreach (self::DATA_TABLES as $name) {
            if (Schema::hasColumn($name, 'legacy_data')) {
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn('legacy_data'));
            }
        }
    }
};
