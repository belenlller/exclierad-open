<?php

namespace App\Support;

/**
 * Terminología por instancia (config/terminologia.php). El texto por omisión (radiología) se queda
 * en el código; el perfil de la instancia solo sustituye claves. Sin `if` por nombre de empresa:
 * el perfil sale de TERMINOLOGIA o del módulo de la instancia (FEATURE_HEMODIALISIS).
 */
final class Terms
{
    public static function profile(): string
    {
        $forced = (string) config('terminologia.perfil', '');
        if ($forced !== '') {
            return $forced;
        }

        return Hemodialysis::enabled() ? 'hemodialisis' : 'radiologia';
    }

    /** Sustituciones del perfil activo: [clave => texto]. */
    public static function overrides(): array
    {
        return (array) config('terminologia.perfiles.'.self::profile().'.textos', []);
    }

    /** Texto de una clave: el del perfil, o el de omisión que trae el código. */
    public static function text(string $key, string $default): string
    {
        return self::overrides()[$key] ?? $default;
    }

    /** Widgets del tablero que no aplican a este tipo de centro. */
    public static function hiddenWidgets(): array
    {
        return (array) config('terminologia.perfiles.'.self::profile().'.widgets_ocultos', []);
    }

    /** Tipos de nota clínica que no se ofrecen al crear en este tipo de centro (BM-06). */
    public static function hiddenNoteTypes(): array
    {
        return (array) config('terminologia.perfiles.'.self::profile().'.notas_ocultas', []);
    }

    /** Tipos de reporte (ReportController) que no aplican a este tipo de centro. */
    public static function hiddenReports(): array
    {
        return (array) config('terminologia.perfiles.'.self::profile().'.reportes_ocultos', []);
    }

    /** Vistas del menú (ViewRegistry) que no existen en este tipo de centro, ni para el Administrador (BM-06). */
    public static function hiddenViews(): array
    {
        return (array) config('terminologia.perfiles.'.self::profile().'.vistas_ocultas', []);
    }
}
