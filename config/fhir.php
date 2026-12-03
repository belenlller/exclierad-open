<?php

/*
|--------------------------------------------------------------------------
| Nodo FHIR R4 (red de salud Exclie) — solo lectura
|--------------------------------------------------------------------------
|
| Ver docs/NODO_FHIR.md. Cada centro es un NODO: Exclie EMR (Exclie ID +
| Bóveda) lo consulta de servidor a servidor con client_credentials, por CURP y con el consentimiento
| que el paciente dio en Exclie. El original se queda en el nodo; Exclie lee por referencia.
|
| APAGADO por omisión: sin FHIR_ENABLED=true todas las rutas /fhir y /visor/firmado responden 404.
| Una instalación de un cliente lo enciende solo cuando exista el convenio con Exclie.
|
*/

return [

    'enabled' => (bool) env('FHIR_ENABLED', false),

    // demo   = acepta cualquier X-Exclie-Consent con prefijo «demo-» (consentimiento SIMULADO, solo para
    //          demostraciones) además de los registrados en fhir_consents;
    // strict = solo consentimientos registrados y vigentes en fhir_consents (producción).
    'consent_mode' => env('FHIR_CONSENT_MODE', 'strict') === 'demo' ? 'demo' : 'strict',

    // Límite por cliente (peticiones por minuto) sobre los recursos y el proxy DICOMweb.
    'rate_limit_per_minute' => max(1, (int) env('FHIR_RATE_LIMIT', 60)),

    // Fijos por contrato: token de 15 min y alcance de solo lectura.
    'token_ttl_seconds' => 900,
    'scope' => 'system/*.read',

    // Enlaces firmados (PDF del informe y visor) de 15 min.
    'signed_url_ttl_seconds' => 900,

    // Puerta de emergencia: informes de los últimos N días.
    'break_glass_report_days' => 30,

];
