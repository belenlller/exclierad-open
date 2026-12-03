<?php

/*
|--------------------------------------------------------------------------
| Interfaz HL7 v2.x (docs/HL7.md)
|--------------------------------------------------------------------------
|
| Entrada por MLLP (`php artisan hl7:escuchar`): ADT A01/A04/A08/A40 y órdenes ORM^O01 / OMI^O23.
| Salida con cola y reintentos (`php artisan hl7:enviar`): ORU^R01 al aprobar el informe y ORM^O01 de
| cambio de estado de las órdenes recibidas. Orígenes y destinos se dan de alta en /integraciones/hl7.
|
| APAGADO por omisión: sin HL7_ENABLED=true el oyente no arranca y no se encola nada de salida.
|
*/

return [

    'enabled' => (bool) env('HL7_ENABLED', false),

    // Dónde escucha el oyente MLLP. 2575 es el puerto registrado para HL7 sobre MLLP.
    'listen_host' => env('HL7_LISTEN_HOST', '127.0.0.1'),
    'listen_port' => (int) env('HL7_LISTEN_PORT', 2575),

    // Cómo nos presentamos en MSH-3 / MSH-4 de lo que mandamos (y en los ACK).
    'sending_application' => env('HL7_SENDING_APPLICATION', 'RIS'),
    'sending_facility' => env('HL7_SENDING_FACILITY', 'IMAGEN'),

    // Autoridad asignadora de nuestro número de expediente en PID-3 (CX.4).
    'assigning_authority' => env('HL7_ASSIGNING_AUTHORITY', 'RIS'),

    // Versión por omisión de los mensajes de salida (cada destino puede fijar la suya).
    'version' => env('HL7_VERSION', '2.5.1'),

    // Espera entre reintentos de un mensaje de salida (minutos); el último valor se repite.
    'retry_minutes' => [1, 2, 5, 10, 30, 60],

    // Sistemas que no están dados de alta como origen: false = se rechazan (AR). Con true se registran solos, pero
    // nacen sin IP permitidas y no reciben nada hasta que alguien se las dé en /integraciones/hl7.
    'accept_unknown_origins' => (bool) env('HL7_ACCEPT_UNKNOWN_ORIGINS', false),

    // Topes del oyente (revisión de seguridad 2.0, I7 y M2): clientes conectados a la vez, tamaño de un mensaje
    // (un ADT u orden pesa unos KB) y segundos para que el cliente lea su ACK.
    'max_clients' => (int) env('HL7_MAX_CLIENTES', 20),
    'max_message_kb' => (int) env('HL7_MAX_MENSAJE_KB', 2048),
    'write_timeout' => (int) env('HL7_PLAZO_ESCRITURA', 10),

    // Bitácora: lo que se guarda de cada mensaje de un origen autorizado (lo rechazado sin origen conocido solo
    // guarda su MSH), y días tras los que `hl7:depurar` vacía el texto de los mensajes (quedan tipo, fechas,
    // estado, huella y tamaño; no borra filas).
    'max_logged_kb' => (int) env('HL7_BITACORA_MAX_KB', 256),
    'retention_days' => (int) env('HL7_BITACORA_DIAS', 90),
];
