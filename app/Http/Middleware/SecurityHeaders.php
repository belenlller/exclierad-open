<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cabeceras de seguridad globales (M-010, SIRES/NOM-024 SGSI GIIS-A004). Va al frente de la pila
 * global, así que también cubre las páginas de error. NO pisa lo que ya puso uno más específico
 * (p. ej. `PortalSecurityHeaders` fija `Referrer-Policy: no-referrer` en el portal).
 * La CSP va aparte, con nonce: `ContentSecurityPolicy`.
 *
 * Detrás del nginx del servidor, nginx manda HSTS, nosniff y X-Frame-Options a todo (también a los
 * estáticos). Para que no salgan dos veces, la propuesta de la revisión web interna
 * oculta esas tres de PHP con `fastcgi_hide_header`. Aquí se quedan para cuando la app corre sin ese
 * nginx (beta local, Cloud Run, pruebas).
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        // HSTS solo sobre HTTPS (trustProxies ya resuelve el esquema detrás de Cloud Run).
        if ($request->isSecure() && ! $headers->has('Strict-Transport-Security')) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        foreach ([
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            // Micrófono solo del propio origen (dictado); lo demás, apagado para cualquier marco.
            'Permissions-Policy' => (string) config('security.permissions_policy'),
        ] as $name => $value) {
            if ($value === '') {
                continue;
            }
            if (! $headers->has($name)) {
                $headers->set($name, $value);
            }
        }

        // Defensa en profundidad: la imagen ya trae expose_php=Off.
        $headers->remove('X-Powered-By');
        header_remove('X-Powered-By');

        return $response;
    }
}
