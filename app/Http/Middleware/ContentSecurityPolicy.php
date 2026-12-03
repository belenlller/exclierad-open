<?php

namespace App\Http\Middleware;

use App\Support\ContentSecurityPolicy as Policy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Content-Security-Policy de los documentos HTML (M-4). Middleware global: cubre también las páginas
 * de error de rutas que no existen. Genera el nonce de la petición ANTES de que se pinte la vista, para
 * que @vite, @routes y los impresos lo lleven.
 *
 * No toca lo que no es HTML (JSON de Inertia, PDF, DICOM, archivos): el visor de PDF de Chrome se
 * bloquea si el PDF trae `object-src 'none'`. Tampoco pisa una política propia (el visor OHIF pone la suya).
 * Con `npm run dev` (Vite en otro puerto) no se manda: los scripts llegan de otro origen.
 */
class ContentSecurityPolicy
{
    public function handle(Request $request, Closure $next): Response
    {
        $header = Policy::headerName();
        if ($header === null || Vite::isRunningHot()) {
            return $next($request);
        }

        Vite::useCspNonce();

        $response = $next($request);

        if ($response instanceof BinaryFileResponse || $response instanceof StreamedResponse
            || $response->headers->has('Content-Security-Policy')
            || $response->headers->has('Content-Security-Policy-Report-Only')) {
            return $response;
        }

        $type = (string) $response->headers->get('Content-Type', '');
        if ($type !== '' && ! str_starts_with(strtolower($type), 'text/html')) {
            return $response;
        }

        $response->headers->set($header, Policy::forApp((string) Vite::cspNonce()));

        return $response;
    }
}
