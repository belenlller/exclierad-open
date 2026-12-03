<?php

/*
 * Módulo de informes de la cédula PACS/RIS: envío del informe al PACS (52) y SR DICOM (120).
 * El envío usa DCMTK (dcmencap, xml2dsr, storescu) contra el PACS por DIMSE C-STORE.
 */
return [
    'pacs_send' => [
        // Apagado por omisión: se enciende por instalación cuando el PACS acepta al RIS como emisor.
        'enabled' => (bool) env('INFORMES_PACS_SEND', false),
        'host' => env('INFORMES_PACS_HOST', '127.0.0.1'),
        'port' => (int) env('INFORMES_PACS_PORT', 4242),
        'called_aet' => env('INFORMES_PACS_AET', 'ORTHANC'),
        'calling_aet' => env('INFORMES_RIS_AET', 'EXCLIERAD'),
        'timeout' => (int) env('INFORMES_PACS_TIMEOUT', 30),
    ],
    // Carpeta de los binarios de DCMTK (en las Mac, Homebrew).
    'dcmtk_bin' => env('DCMTK_BIN', '/opt/homebrew/bin'),
    // Raíz para los UID que genera el RIS: 2.25 + UUID (ISO/IEC 9834-8), no requiere registro.
    'uid_root' => '2.25',

    // Matriz 2, renglones 24, 61 y 62: documentos del paciente (históricos, digitalizados, CDA).
    'documentos' => [
        'max_mb' => (int) env('INFORMES_DOCUMENTOS_MAX_MB', 25),
        // Conversión de DOC y RTF a HTML con la herramienta nativa de macOS; sin ella, se avisa.
        'textutil' => env('INFORMES_TEXTUTIL', '/usr/bin/textutil'),
        'convert_timeout' => (int) env('INFORMES_DOCUMENTOS_TIMEOUT', 20),
        // Autoridad que asigna el número de paciente en sourcePatientInfo (PID-3). Vacía: la marca.
        'assigning_authority' => env('XDS_ASSIGNING_AUTHORITY', ''),
    ],
];
