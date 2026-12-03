<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subida por partes (chunked) de DICOM grandes (hasta 2 GB): Cloud Run topa en ~32 MB por petición,
 * así que el ZIP se sube en trozos a GCS y se ensambla con compose. La fila study_images se crea al
 * iniciar (status=uploading) y se finaliza al completar (status=ready / error).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('study_images', function (Blueprint $table) {
            $table->string('status', 20)->default('ready')->after('study_id'); // uploading|processing|ready|error
            $table->uuid('upload_uuid')->nullable()->unique()->after('status');
            $table->unsignedInteger('total_chunks')->nullable()->after('upload_uuid');
            $table->unsignedInteger('uploaded_chunks')->default(0)->after('total_chunks');
            $table->unsignedBigInteger('size_bytes')->nullable()->after('uploaded_chunks');
            $table->string('original_name')->nullable()->after('size_bytes');
            $table->text('error_message')->nullable()->after('original_name');
        });
    }

    public function down(): void
    {
        Schema::table('study_images', function (Blueprint $table) {
            $table->dropColumn([
                'status', 'upload_uuid', 'total_chunks', 'uploaded_chunks',
                'size_bytes', 'original_name', 'error_message',
            ]);
        });
    }
};
