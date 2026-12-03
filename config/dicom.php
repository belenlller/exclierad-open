<?php

/*
 * Servicios DICOM propios del RIS (docs/DICOM_MWL_MPPS.md):
 *  - Modality Worklist (MWL): el RIS escribe un archivo por procedimiento programado y `wlmscpfs`
 *    (DCMTK) lo sirve por C-FIND a las modalidades.
 *  - MPPS: receptor N-CREATE / N-SET (comando rad:mpps-scp) que mueve el estado del estudio.
 * Todo apagado por omisión: se enciende por instancia en el .env, sin tocar código.
 */
return [
    // Carpeta de los binarios de DCMTK (dump2dcm, wlmscpfs). En las Mac con Homebrew: /opt/homebrew/bin.
    'dcmtk_bin' => env('DCMTK_BIN', '/opt/homebrew/bin'),

    'mwl' => [
        'enabled' => (bool) env('DICOM_MWL_ENABLED', false),

        // Raíz de la base de worklist de wlmscpfs: una subcarpeta por AE Title del servidor MWL.
        'dir' => env('DICOM_MWL_DIR', storage_path('app/dicom/worklist')),

        // AE Title y puerto del servidor MWL cuando la unidad no tiene los suyos (branches.dicom_aet / dicom_port).
        'aet' => env('DICOM_MWL_AET', 'RIS_MWL'),
        'port' => (int) env('DICOM_MWL_PORT', 11112),
        // Asociaciones a la vez en wlmscpfs (DCMTK trae 50). wlmscpfs no sabe escuchar en una sola interfaz ni
        // filtrar por AE que llama: el filtro de origen es pf (`rad:mwl-scp --pf`, docs/DICOM_MWL_MPPS.md).
        'max_associations' => (int) env('DICOM_MWL_MAX_ASOCIACIONES', 10),

        // Publicar también las citas AGENDADAS (no solo al registrar la admisión). La cédula pide la admisión.
        'publish_scheduled' => (bool) env('DICOM_MWL_PUBLISH_SCHEDULED', false),

        // Días que un procedimiento sin adquirir sigue en la worklist antes de retirarse solo (rad:mwl-sync).
        'retention_days' => (int) env('DICOM_MWL_RETENTION_DAYS', 3),

        // Juego de caracteres del archivo. ISO_IR 100 (Latin-1) lo entienden todas las modalidades;
        // ISO_IR 192 (UTF-8) solo las recientes.
        'charset' => env('DICOM_MWL_CHARSET', 'ISO_IR 100'),

        // Prefijo del AccessionNumber (SH, máximo 16 caracteres con el folio).
        'accession_prefix' => env('DICOM_ACCESSION_PREFIX', 'A'),

        // Código de modalidad del catálogo de la app → modalidad DICOM (0008,0060) de la worklist.
        'modality_map' => [
            'TC' => 'CT', 'CT' => 'CT',
            'RM' => 'MR', 'MR' => 'MR',
            'RX' => 'DX', 'DX' => 'DX', 'CR' => 'CR',
            'US' => 'US',
            'MG' => 'MG',
            'DO' => 'BMD',
            'NM' => 'NM', 'PT' => 'PT', 'XA' => 'XA', 'RF' => 'RF',
        ],
    ],

    'mpps' => [
        'aet' => env('DICOM_MPPS_AET', 'RIS_MPPS'),
        'port' => (int) env('DICOM_MPPS_PORT', 11113),
        // Segundos de espera sin datos dentro de una asociación (ARTIM).
        'timeout' => (int) env('DICOM_MPPS_TIMEOUT', 30),
        // Exigir que el AE Title llamado sea el del receptor. Falso = acepta cualquier AE llamado.
        'strict_called_aet' => (bool) env('DICOM_MPPS_STRICT_AET', false),

        // Revisión de seguridad 2.0 (I4, I5, I10). Interfaz donde escucha: por omisión solo la máquina; en un
        // hospital, la IP de la interfaz de la red de modalidades (nunca 0.0.0.0 en un servidor con IP pública).
        'host' => env('DICOM_MPPS_HOST', '127.0.0.1'),
        // Solo equipos activos: el AE que llama tiene que ser el AE Title de un equipo y, con la IP exigida, la
        // conexión tiene que venir de la IP de ese equipo (Equipos › IP).
        'require_known_ae' => (bool) env('DICOM_MPPS_SOLO_EQUIPOS', true),
        'require_equipment_ip' => (bool) env('DICOM_MPPS_EXIGIR_IP', true),
        // Topes: procesos hijos vivos (una asociación cada uno), comando + dataset de un mensaje y plazo total
        // de una asociación (el de `timeout` es por lectura).
        'max_children' => (int) env('DICOM_MPPS_MAX_PROCESOS', 10),
        'max_message_kb' => (int) env('DICOM_MPPS_MAX_MENSAJE_KB', 1024),
        'association_seconds' => (int) env('DICOM_MPPS_PLAZO_ASOCIACION', 120),
    ],
];
