<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Revisión de seguridad 2.0 (H1, I6, I7). Solo agrega columnas:
 *  - hl7_endpoints.allow_merge: el origen puede unificar expedientes (ADT^A40). Apagado por omisión.
 *  - hl7_endpoints.allow_internal_ids: el origen puede ubicar expedientes por nuestro folio interno (PID-3 con la
 *    autoridad propia, HL7_ASSIGNING_AUTHORITY). Apagado por omisión: los folios son secuenciales.
 *  - hl7_messages.payload_hash y payload_bytes: huella y tamaño del mensaje completo, para distinguir un reenvío
 *    (mismo contenido) de un MSH-10 repetido con otro contenido, y para guardar recortado sin perder el dato.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hl7_endpoints', function (Blueprint $table) {
            $table->boolean('allow_merge')->default(false);
            $table->boolean('allow_internal_ids')->default(false);
        });

        Schema::table('hl7_messages', function (Blueprint $table) {
            $table->string('payload_hash', 64)->nullable();
            $table->unsignedInteger('payload_bytes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('hl7_messages', function (Blueprint $table) {
            $table->dropColumn(['payload_hash', 'payload_bytes']);
        });

        Schema::table('hl7_endpoints', function (Blueprint $table) {
            $table->dropColumn(['allow_merge', 'allow_internal_ids']);
        });
    }
};
