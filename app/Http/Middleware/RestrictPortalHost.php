<?php

namespace App\Http\Middleware;

use App\Support\PortalUrl;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * El host del portal (PORTAL_URL, p. ej. resultados.<dominio>) sirve SOLO el portal de pacientes:
 * /resultados, /portal, el visor (/ohif, /api/dicomweb, /pacs) y sus archivos estáticos. Cualquier otra
 * ruta (login del personal, lista de trabajo, catálogos…) responde 404 ahí. Todo lo que sale por ese
 * host lleva además las cabeceras del portal (noindex, no-store, no-referrer).
 *
 * Las cookies de sesión son por host (SESSION_DOMAIN vacío): la del portal no sirve en el sistema
 * interno ni al revés.
 */
class RestrictPortalHost
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! PortalUrl::isPortalHost($request->getHost())) {
            return $next($request);
        }

        if ($request->path() === '/') {
            return $this->secure(redirect('/resultados'));
        }

        // Fuera del portal: la página 404 con marca, pero también con las cabeceras del portal (un
        // abort() aquí saldría sin ellas, porque la excepción se pinta fuera de este middleware).
        if (! $request->is(...config('portal.host_paths', []))) {
            return $this->secure(app(ExceptionHandler::class)->render($request, new NotFoundHttpException));
        }

        return $this->secure($next($request));
    }

    private function secure(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        if (! $response->headers->has('Cache-Control') || ! str_contains((string) $response->headers->get('Cache-Control'), 'no-store')) {
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private, max-age=0');
        }

        return $response;
    }
}
