<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cédula 119 y 126: primer nivel de firma. Quien transcribe sin perfil de firma (el residente) firma su
 * transcripción y la deja por validar; el segundo nivel es la firma del maestro al aprobar. Solo agrega.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interpretations', function (Blueprint $table) {
            $table->timestamp('transcription_signed_at')->nullable()->after('reviewed_at');
        });
    }

    public function down(): void
    {
        Schema::table('interpretations', function (Blueprint $table) {
            $table->dropColumn('transcription_signed_at');
        });
    }
};
