<?php

namespace App\Support;

/**
 * Políticas Content-Security-Policy (M-4 del beta, defensa contra XSS en portales con datos de salud).
 *
 *  - App (Inertia + Vite): scripts solo del propio origen o con el nonce de la petición (los de Vite, la
 *    tabla de rutas de Ziggy y los botones de los impresos). Nada de terceros: ni scripts, ni conexiones,
 *    ni fuentes. Estilos en línea permitidos: Vue, Reka UI y ECharts los escriben y no ejecutan código.
 *  - Visor OHIF (public/ohif): su index.html trae scripts en línea; se autorizan por hash (si cambia el
 *    archivo, cambia el hash) más WebAssembly para los códecs, workers desde blob: y, por defecto,
 *    'unsafe-eval' (ndarray y Emscripten compilan funciones; config security.csp.ohif_unsafe_eval).
 *    Google Fonts queda fuera a propósito: con COEP ya no carga y el visor usa la fuente del sistema.
 */
final class ContentSecurityPolicy
{
    /** Nombre de la cabecera según config/security.php, o null si la CSP está apagada. */
    public static function headerName(): ?string
    {
        if (! config('security.csp.enabled', true)) {
            return null;
        }

        return config('security.csp.report_only') ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy';
    }

    public static function forApp(string $nonce): string
    {
        return self::build([
            'default-src' => ["'self'"],
            'script-src' => ["'self'", "'nonce-{$nonce}'"],
            'style-src' => ["'self'", "'unsafe-inline'"],
            'img-src' => ["'self'", 'data:', 'blob:', ...self::extra('img_src')],
            'font-src' => ["'self'", 'data:'],
            'connect-src' => ["'self'", ...self::extra('connect_src')],
            'media-src' => ["'self'", 'blob:'],
            'worker-src' => ["'self'", 'blob:'],
            'frame-src' => ["'self'", 'blob:'],
            'object-src' => ["'none'"],
            'base-uri' => ["'self'"],
            'form-action' => ["'self'"],
            'frame-ancestors' => ["'self'"],
        ]);
    }

    /** Política del documento del visor a partir de su index.html (hashes de los scripts en línea). */
    public static function forOhif(string $html): string
    {
        return self::build([
            'default-src' => ["'self'"],
            'script-src' => array_values(array_filter([
                "'self'",
                "'wasm-unsafe-eval'",
                config('security.csp.ohif_unsafe_eval', true) ? "'unsafe-eval'" : null,
                ...self::inlineScriptHashes($html),
            ])),
            'style-src' => ["'self'", "'unsafe-inline'"],
            'img-src' => ["'self'", 'data:', 'blob:'],
            'font-src' => ["'self'", 'data:'],
            'connect-src' => ["'self'", 'data:', 'blob:', ...self::collabWebSocket()],
            'media-src' => ["'self'", 'blob:'],
            'worker-src' => ["'self'", 'blob:'],
            // Documentos PDF encapsulados en DICOM: el visor los muestra desde blob:.
            'frame-src' => ["'self'", 'blob:'],
            'object-src' => ["'self'", 'blob:'],
            'base-uri' => ["'self'"],
            'form-action' => ["'self'"],
            'frame-ancestors' => ["'self'"],
        ]);
    }

    /**
     * WebSocket de Reverb para la colaboración (docs/COLABORACION.md), solo si está encendida y en otro origen
     * (COLLAB_WS_HOST). Detrás de nginx, en el mismo dominio, basta 'self'.
     *
     * @return list<string>
     */
    private static function collabWebSocket(): array
    {
        $host = (string) config('colaboracion.ws.host');
        if (! config('colaboracion.enabled') || $host === '' || preg_match('/^[A-Za-z0-9.\-]+$/', $host) !== 1) {
            return [];
        }
        $scheme = config('colaboracion.ws.scheme') === 'ws' ? 'ws' : 'wss';
        $port = (int) config('colaboracion.ws.port');

        return [$scheme.'://'.$host.($port > 0 ? ':'.$port : '')];
    }

    /** @return list<string> fuentes 'sha256-…' de cada <script> en línea (sin src) del HTML. */
    public static function inlineScriptHashes(string $html): array
    {
        preg_match_all('#<script\b(?![^>]*\bsrc\s*=)[^>]*>(.*?)</script>#is', $html, $m);

        $hashes = [];
        foreach ($m[1] as $body) {
            if (trim($body) !== '') {
                $hashes[] = "'sha256-".base64_encode(hash('sha256', $body, true))."'";
            }
        }

        return array_values(array_unique($hashes));
    }

    /** @return list<string> orígenes extra de config/security.php (solo https:, wss: o 'self'). */
    private static function extra(string $key): array
    {
        return array_values(array_filter(
            (array) config("security.csp.{$key}", []),
            fn ($source) => is_string($source) && preg_match('#^(https://|wss://)[A-Za-z0-9.\-]+(:\d+)?/?$#', $source) === 1,
        ));
    }

    /** @param  array<string, list<string>>  $directives */
    private static function build(array $directives): string
    {
        $parts = [];
        foreach ($directives as $name => $sources) {
            $parts[] = $name.' '.implode(' ', $sources);
        }

        return implode('; ', $parts);
    }
}
