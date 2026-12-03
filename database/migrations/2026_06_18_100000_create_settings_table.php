<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ajustes del sistema (clave/valor) a nivel instalación.
 * Punto de partida para separar RIS/LIS por cliente: feature flags como
 * `worklist_enabled` deciden qué módulos ve la plataforma. Región (país/idioma)
 * vive aquí también. El valor se guarda como JSON para soportar bool/string/num.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->json('value')->nullable();
            $table->timestamps();
        });

        // Semillas: valores por defecto (RIS activo, México/Español).
        DB::table('settings')->insert([
            ['key' => 'worklist_enabled', 'value' => json_encode(true), 'created_at' => now(), 'updated_at' => now()],
            ['key' => 'country',          'value' => json_encode('MX'), 'created_at' => now(), 'updated_at' => now()],
            ['key' => 'language',         'value' => json_encode('es'), 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
    }
};
