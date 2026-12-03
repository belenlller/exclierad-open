<?php

namespace App\Http\Controllers;

use App\Support\Brand;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rutas fijas del sitio que van fuera del grupo `web` (sin sesión ni cookies): bootstrap/app.php.
 */
class SiteController extends Controller
{
    /**
     * Monitoreo (estado.sh y alertas del servidor): «OK» en texto plano. Sin la vista de Laravel, que
     * delataba el framework (hallazgo m-10 del beta), y sin nada que revelar.
     */
    public function health(): Response
    {
        return response('OK', 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** /favicon.ico de la marca (BRAND_FAVICON_ICO); sin uno configurado, 404 en lugar de un archivo vacío. */
    public function favicon(): BinaryFileResponse
    {
        $file = Brand::faviconIcoFile();
        abort_if($file === null, 404);

        return response()->file($file, [
            'Content-Type' => 'image/x-icon',
            'Cache-Control' => 'public, max-age=604800',
        ]);
    }
}
