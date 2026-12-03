<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Módulos quirúrgicos/hospitalarios (quirófano, expediente Qx, CEYE, camas/carro rojo, inventario
 * avanzado). Apagados por defecto en el demo de RIS-PACS y fuera de la configuración visible;
 * el código se conserva para el futuro módulo de Biopsias.
 */
final class SurgicalModules
{
    /** Banderas (tabla settings) de estos módulos. Todas false por defecto. */
    public const FLAGS = ['quirofano_enabled', 'expediente_qx_enabled', 'inventario_avanzado_enabled'];

    public static function anyEnabled(): bool
    {
        foreach (self::FLAGS as $flag) {
            if ((bool) Setting::get($flag, false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * ¿Se muestran sus interruptores (y sus vistas en el editor de permisos)? Solo si la
     * instalación lo pide (MODULES_SURGICAL_VISIBLE) o si alguno ya está encendido: así nadie
     * se queda sin poder apagar un módulo que esté activo.
     */
    public static function settingsVisible(): bool
    {
        return (bool) config('modules.surgical_visible', false) || self::anyEnabled();
    }

    /** CEYE, camas y carro rojo dependen del módulo de quirófano. */
    public static function hospitalEnabled(): bool
    {
        return (bool) Setting::get('quirofano_enabled', false);
    }

    /** ¿Esta vista del registro depende de un módulo quirúrgico? */
    public static function isSurgicalFeature(?string $feature): bool
    {
        return $feature !== null && in_array($feature, self::FLAGS, true);
    }
}
