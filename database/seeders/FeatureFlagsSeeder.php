<?php

namespace Database\Seeders;

use App\Models\Setting;
use App\Support\DemoAccess;
use Illuminate\Database\Seeder;

/**
 * Banderas del sistema con su valor POR DEFECTO. Idempotente y no destructivo: solo escribe una
 * bandera si FALTA; nunca enciende (ni apaga) una que ya exista. Lección aprendida en otro sistema de la familia: un seeder que
 * enciende una bandera la vuelve a encender en cada arranque y pisa la decisión del administrador.
 *
 * Los módulos quirúrgicos/hospitalarios (quirófano, expediente Qx, CEYE/camas, inventario avanzado)
 * quedan APAGADOS: el demo es un RIS-PACS. Su código se conserva (futuro módulo de Biopsias).
 */
class FeatureFlagsSeeder extends Seeder
{
    /** @var array<string, bool> */
    public const DEFAULTS = [
        'worklist_enabled' => true,
        'quirofano_enabled' => false,
        'expediente_qx_enabled' => false,
        'inventario_avanzado_enabled' => false,
        'proc_hospitalario' => false,
        // Biopsias (procedimientos intervencionistas): visible en el demo; reutiliza código quirúrgico.
        'biopsias_enabled' => true,
        // Ilustración para paciente en mastografía: encendida por omisión (decisión de producto, 2026-11-20). Como
        // todas, solo se escribe si falta; si el administrador la apagó, se queda apagada.
        \App\Http\Middleware\EnsureIlustracionEnabled::FLAG => true,
        DemoAccess::CLINIC_LIVE => false,
        DemoAccess::QUICK_ACCESS => true,
    ];

    public function run(): void
    {
        // PA-15: la instancia de hemodiálisis no hace biopsias; arranca con el módulo apagado.
        $defaults = self::DEFAULTS;
        if (\App\Support\Hemodialysis::enabled()) {
            $defaults['biopsias_enabled'] = false;
        }
        foreach ($defaults as $key => $value) {
            if (! Setting::has($key)) {
                Setting::set($key, $value);
            }
        }
    }
}
