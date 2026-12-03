<?php

namespace App\Support;

/**
 * URLs del portal de resultados. Los enlaces que se entregan al paciente (QR, correo, WhatsApp,
 * ficha) siempre apuntan al host del portal (`PORTAL_URL`, p. ej. https://resultados.<dominio>),
 * aunque el personal los genere desde el sistema interno. Sin `PORTAL_URL`, se usa el host de la app.
 */
class PortalUrl
{
    public static function route(string $name, array $parameters = []): string
    {
        $base = config('portal.url');

        if (! $base) {
            return route($name, $parameters);
        }

        return $base.route($name, $parameters, false);
    }

    /** ¿La petición llegó por el host exclusivo del portal? */
    public static function isPortalHost(?string $host): bool
    {
        $portalHost = config('portal.host');

        return $portalHost !== null && $host !== null && strcasecmp($portalHost, $host) === 0;
    }
}
