<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Editor profesional del informe y triple firma (matriz 2, renglón 60). Aditiva.
 *
 * - report_images: imágenes clave que el médico inserta en el informe (subidas, pegadas o tomadas de
 *   los cuadros del estudio). El informe solo guarda su enlace (/informes/imagenes/{id}); el archivo
 *   vive en el disco privado, reprocesado con GD para quitarle metadatos.
 * - study_types.report_signature_levels: firmas que pide el informe de ese servicio (1, 2 o 3). Nulo
 *   o 1 es lo de siempre: firma quien aprueba.
 * - interpretation_signatures: firmas de elaboración y revisión de una versión del informe, con la
 *   huella SHA-256 del contenido firmado. Cada versión es un renglón distinto de interpretations,
 *   así que corregir el informe deja sin efecto las firmas de la versión anterior.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('report_images')) {
            Schema::create('report_images', function (Blueprint $table) {
                $table->id();
                $table->foreignId('study_id')->constrained('studies')->restrictOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('disk', 32);
                $table->string('path', 255);
                $table->string('mime', 32);
                $table->unsignedInteger('size_bytes');
                $table->char('sha256', 64);
                $table->unsignedSmallInteger('width');
                $table->unsignedSmallInteger('height');
                $table->string('alt', 191)->nullable();
                $table->string('source', 16)->default('subida'); // subida | cuadro
                $table->timestamps();
                $table->index('study_id');
            });
        }

        if (! Schema::hasColumn('study_types', 'report_signature_levels')) {
            Schema::table('study_types', function (Blueprint $table) {
                $table->unsignedTinyInteger('report_signature_levels')->nullable();
            });
        }

        if (! Schema::hasTable('interpretation_signatures')) {
            Schema::create('interpretation_signatures', function (Blueprint $table) {
                $table->id();
                $table->foreignId('interpretation_id')->constrained('interpretations')->restrictOnDelete();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->string('level', 16); // elaboracion | revision
                $table->char('content_sha256', 64);
                $table->timestamp('signed_at');
                $table->timestamps();
                $table->unique(['interpretation_id', 'level']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('interpretation_signatures');
        if (Schema::hasColumn('study_types', 'report_signature_levels')) {
            Schema::table('study_types', function (Blueprint $table) {
                $table->dropColumn('report_signature_levels');
            });
        }
        Schema::dropIfExists('report_images');
    }
};
