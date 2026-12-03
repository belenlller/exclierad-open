<?php

/*
 * Colaboración en tiempo real sobre un estudio (cédula 55 a 59, 62 a 65 y 68). Apagada por omisión.
 * Documentación: docs/COLABORACION.md. Necesita Laravel Reverb corriendo (php artisan reverb:start) y
 * BROADCAST_CONNECTION=reverb con las variables REVERB_* (config/reverb.php y config/broadcasting.php).
 */
return [
    'enabled' => (bool) env('COLLAB_ENABLED', false),

    // Una sesión sin terminar se cierra sola después de estas horas.
    'session_hours' => (int) env('COLLAB_SESSION_HOURS', 12),

    // Anfitrión incluido.
    'max_participants' => (int) env('COLLAB_MAX_PARTICIPANTS', 20),

    // Tope de un mensaje de estado del visor (JSON). Reverb rechaza mensajes de más de REVERB_APP_MAX_MESSAGE_SIZE.
    'state_max_bytes' => 8000,

    // Presupuesto de la foto del visor que se guarda en la caché (segunda revisión de seguridad 2.0, S2): anotaciones
    // por sesión y bytes que suman; sesiones activas por anfitrión y en toda la instalación; cambios por minuto de
    // toda una sesión (además del límite por cuenta de la ruta). Las sesiones vencidas y su foto las retira
    // `colaboracion:depurar`, que también borra de la tabla `cache` las filas vencidas.
    'state_max_annotations' => (int) env('COLLAB_MAX_ANOTACIONES', 100),
    'state_session_max_bytes' => (int) env('COLLAB_SESION_MAX_BYTES', 524288),
    'max_active_sessions_per_user' => (int) env('COLLAB_SESIONES_POR_CUENTA', 5),
    'max_active_sessions' => (int) env('COLLAB_SESIONES_TOTAL', 100),
    'state_per_session_per_minute' => (int) env('COLLAB_CAMBIOS_POR_SESION_MINUTO', 2400),

    'text_max_chars' => 2000,

    // Notas de voz: grabadas en el navegador (MediaRecorder) y subidas por HTTP, no por el WebSocket.
    'voice' => [
        'max_bytes' => (int) env('COLLAB_VOICE_MAX_BYTES', 1_000_000),
        'max_seconds' => (int) env('COLLAB_VOICE_MAX_SECONDS', 120),
        'disk' => 'local',
        'dir' => 'colaboracion',
    ],

    // Dónde encuentra el navegador el WebSocket de Reverb. Vacío = el mismo origen de la app, con nginx pasando
    // /app y /apps a Reverb (lo recomendado; docs/COLABORACION.md). En local: COLLAB_WS_HOST=127.0.0.1,
    // COLLAB_WS_PORT=8080 y COLLAB_WS_SCHEME=ws.
    'ws' => [
        'host' => env('COLLAB_WS_HOST'),
        'port' => env('COLLAB_WS_PORT'),
        'scheme' => env('COLLAB_WS_SCHEME'),
    ],
];
