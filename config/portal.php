<?php

/*
 * Portal de resultados del paciente (p. ej. resultados.<dominio del centro>).
 * Semántica de uso del enlace y del QR: docs/portal-resultados.md.
 */

$portalUrl = env('PORTAL_URL');

return [

    // Interruptor de la instalación (matriz 2, renglón 4): false = los pacientes no entran al sistema. Apaga el
    // portal de resultados y la cuenta del paciente (404), los enlaces y QR que salen al paciente y su acceso
    // a las imágenes. Se lee también en App\Enums\BranchModule::PORTAL. Encendido por omisión, como hasta hoy.
    'patients_enabled' => (bool) env('PATIENT_PORTAL_ENABLED', true),

    // URL pública del portal. Los enlaces y QR que emite el sistema (PDF, correo, WhatsApp, ficha)
    // apuntan aquí aunque se generen desde el host del personal (sistema.<dominio>). Vacío = el host de la propia app.
    'url' => $portalUrl ? rtrim($portalUrl, '/') : null,

    // Host que SOLO sirve el portal: cualquier otra ruta de la app responde 404 en él.
    'host' => $portalUrl ? parse_url($portalUrl, PHP_URL_HOST) : null,

    // Rutas que el host del portal sí sirve (patrones de Request::is).
    'host_paths' => [
        'resultados', 'resultados/*',
        'portal', 'portal/*',
        'ohif', 'ohif/*',
        'api/dicomweb/*',
        'pacs/*',
        // Nodo FHIR de la red de salud y su visor firmado (también pueden vivir en el host del portal).
        'fhir/*', 'visor/firmado',
        'build/*', 'favicon.ico', 'robots.txt', 'up',
    ],

    // Enlace de UN SOLO USO: el primer 2º factor correcto lo sella y ya no abre otra sesión (el paciente
    // pide uno nuevo con su correo o entra con su cuenta). false = cada apertura vuelve a pedir el 2º factor
    // durante todo el TTL (comportamiento anterior). Ver docs/portal-resultados.md.
    'token_single_use' => (bool) env('PORTAL_TOKEN_SINGLE_USE', true),

    // Duración máxima (minutos) de la sesión que abre un enlace tras el 2º factor. Además, la sesión
    // muere en cuanto el token vence, se revoca o se bloquea.
    'token_session_minutes' => (int) env('PORTAL_TOKEN_SESSION_MINUTES', 60),

];
