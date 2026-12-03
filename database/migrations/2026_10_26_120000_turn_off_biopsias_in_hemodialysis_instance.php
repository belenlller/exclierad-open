<?php

use App\Models\Setting;
use App\Support\Hemodialysis;
use Illuminate\Database\Migrations\Migration;

/**
 * PA-15 (decisión de producto, 2026-10-24, «la misma operación que el viejo»): la instancia de hemodiálisis
 * no hace biopsias. Se apaga una sola vez al desplegar; el Administrador puede volver a encenderlo en
 * Configuración (el seeder nunca pisa la bandera). En la instancia principal no hace nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Hemodialysis::enabled()) {
            Setting::set('biopsias_enabled', false);
        }
    }

    public function down(): void
    {
        // Sin reversa automática: la bandera la decide el Administrador desde Configuración.
    }
};
