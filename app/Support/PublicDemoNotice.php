<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Demo\DemoReset;
use Carbon\CarbonImmutable;

/**
 * Aviso del demo público (DEMO_PUBLICO=true): es una demostración y no un sistema en operación, los datos son
 * ficticios, lo que se agregue es de prueba, lo ven otros visitantes y se borra en cada limpieza (demo:restablecer),
 * y no se capturan datos reales de pacientes. Va discreto en toda la app (AppLayout, visor) y con detalle en la
 * pantalla de acceso. Fuera del demo público no existe (prop `demoPublico` en null).
 */
final class PublicDemoNotice
{
    public const CREDITS_PATH = '/creditos-imagenes';

    /** Prop de Inertia `demoPublico` y respuesta de /demo/estado. */
    public static function shared(): ?array
    {
        if (! PublicDemo::enabled()) {
            return null;
        }
        $next = null;
        try {
            $next = DemoReset::enabled() ? DemoReset::nextAt() : null;
        } catch (\Throwable) {
            $next = null; // sin foto o foto dañada: el aviso no dice hora, pero sí que se borra
        }

        return [
            'proxima_limpieza' => $next?->toIso8601String(),
            'proxima_texto' => $next ? self::when($next) : null,
            'horas' => DemoReset::intervalHours(),
            'creditos_url' => self::CREDITS_PATH,
            'nodo_url' => DemoDicomNode::enabled() ? DemoDicomNode::PATH : null,
            'corto' => self::short($next),
        ];
    }

    /** Texto corto de una línea (barra de la app y visor). Sin guiones largos. */
    public static function short(?CarbonImmutable $next): string
    {
        $when = $next ? 'se borra '.self::when($next) : 'se borra en cada limpieza';

        return "Demostración pública: datos ficticios. Lo que agregues lo ven otros visitantes y {$when}. No captures datos reales de pacientes.";
    }

    /** «hoy a las 18:40», «mañana a las 04:00» o «el 21 de noviembre a las 04:00», en la zona de la app. */
    public static function when(CarbonImmutable $at): string
    {
        $tz = (string) config('app.timezone', 'America/Mexico_City');
        $local = $at->setTimezone($tz);
        $today = CarbonImmutable::now($tz)->startOfDay();
        $hour = $local->format('H:i');
        $day = $local->copy()->startOfDay();
        if ($day->equalTo($today)) {
            return "hoy a las {$hour}";
        }
        if ($day->equalTo($today->addDay())) {
            return "mañana a las {$hour}";
        }
        $months = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

        return 'el '.$local->day.' de '.$months[$local->month - 1]." a las {$hour}";
    }
}
