<?php

namespace App\Http\Middleware;

use App\Support\PacsViewerGrant;
use App\Support\PortalUrl;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Puerta del visor (/ohif) y del proxy DICOMweb (/api/dicomweb). Pasan, en este orden:
 *  - el personal (guard web) y la cuenta del paciente (guard patient), como antes;
 *  - sin cuenta, quien traiga la cookie `pacs_gw` con un enlace firmado vigente de ESTA sesión. El permiso queda en
 *    `$request->attributes['pacs_grant']` y DicomWebController lo ata a su StudyInstanceUID.
 * Cookie vencida, alterada o de otra sesión: 401. Sin nada: 401 en la API y al login en el visor.
 */
class AuthorizeImagingAccess
{
    public function __construct(private readonly PacsViewerGrant $grants) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::guard('web')->check()) {
            return $next($request);
        }

        // Con el portal del paciente apagado en la instalación (matriz 2, renglón 4) la cuenta del paciente no ve imágenes.
        if (Auth::guard('patient')->check() && \App\Http\Middleware\BlockPatientPortal::enabled()) {
            return $this->private($next($request));
        }

        $cookie = $request->cookie(PacsViewerGrant::COOKIE);
        if ($cookie !== null) {
            $payload = $this->grants->verify($cookie, $request->session()->getId());
            if ($payload === null || ! $this->grants->stillAuthorized($payload)) {
                abort(401, 'El permiso para ver las imágenes venció. Vuelve a tu resultado y pulsa «Ver imágenes».');
            }
            $request->attributes->set('pacs_grant', $payload);

            return $this->private($next($request));
        }

        if ($request->is('api/*') || $request->expectsJson()) {
            abort(401, 'No autenticado.');
        }

        return PortalUrl::isPortalHost($request->getHost())
            ? redirect()->route('results.portal')
            : redirect()->guest(route('login'));
    }

    /** Las imágenes de un paciente no se guardan en caché del navegador ni se indexan. */
    private function private(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private, max-age=0');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
