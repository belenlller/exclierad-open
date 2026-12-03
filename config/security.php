<?php

/*
|--------------------------------------------------------------------------
| Cabeceras de seguridad de la app
|--------------------------------------------------------------------------
|
| Content-Security-Policy (App\Http\Middleware\ContentSecurityPolicy y App\Support\ContentSecurityPolicy):
| scripts solo del propio origen o con el nonce de la petición (Vite, Ziggy, impresos). El visor OHIF
| lleva su propia política (hashes de sus scripts en línea y WebAssembly).
|
| CSP_REPORT_ONLY=true la manda como Content-Security-Policy-Report-Only: el navegador avisa en la
| consola pero no bloquea (para probar una política nueva sin romper nada).
|
*/

return [

    'csp' => [
        'enabled' => (bool) env('CSP_ENABLED', true),
        'report_only' => (bool) env('CSP_REPORT_ONLY', false),

        // Orígenes extra (separados por espacio) que la app puede necesitar en una instalación concreta,
        // p. ej. un servidor de dictado en otro host. Vacíos = solo el propio origen (lo estricto).
        'connect_src' => array_values(array_filter(explode(' ', (string) env('CSP_CONNECT_SRC', '')))),
        'img_src' => array_values(array_filter(explode(' ', (string) env('CSP_IMG_SRC', '')))),

        // El visor OHIF compila funciones en tiempo de ejecución (ndarray en el hilo principal y los
        // códecs de Emscripten): sin 'unsafe-eval' no abre ciertas series. Sigue sin scripts de terceros
        // ni en línea que no estén en su index.html. Solo aplica al documento /ohif, nunca a la app.
        'ohif_unsafe_eval' => (bool) env('CSP_OHIF_UNSAFE_EVAL', true),
    ],

    // Permissions-Policy de toda la app: micrófono solo para el propio origen (dictado local) y cámara solo
    // para el propio origen (matriz 2, renglones 41 y 58: leer códigos de barras y QR con la cámara del
    // navegador; el navegador pide permiso a la persona); ubicación, pagos, USB y demás, apagados.
    // Vacío = no se manda. Para volver a apagar la cámara: PERMISSIONS_POLICY con camera=().
    'permissions_policy' => env('PERMISSIONS_POLICY', 'microphone=(self), camera=(self), geolocation=(), payment=(), usb=()'),

];
