<?php

/*
| Medios: grabado de discos DICOM (cédula 47-53), carga de estudios previos desde CD/DVD (6) y objetos no
| DICOM llevados al estándar (5). Todo corre con DCMTK nativo (dcmmkdir, dcmsend, pdf2dcm, img2dcm,
| dump2dcm, dcm2img, dcmdump, dcmodify). Ver docs/MEDIOS_DISCOS.md y docs/NO_DICOM_XDS.md.
*/

return [
    // Carpeta de los binarios de DCMTK (Homebrew en las dos Mac).
    'dcmtk_bin' => env('DCMTK_BIN', '/opt/homebrew/bin'),
    // ffmpeg/ffprobe para pasar video a H.264 (solo lo usa el encapsulado de video).
    'ffmpeg' => env('MEDIOS_FFMPEG', '/opt/homebrew/bin/ffmpeg'),
    'ffprobe' => env('MEDIOS_FFPROBE', '/opt/homebrew/bin/ffprobe'),

    // Destino DICOM para ESCRIBIR en el PACS (C-STORE). Es un canal aparte del usuario REST de solo
    // lectura de Orthanc: sin host, nada se envía. En Orthanc: DicomServerEnabled y el AE de la app en
    // DicomModalities (o DicomAlwaysAllowStore). El AE del PACS lo pide DicomCheckCalledAet.
    'store' => [
        'host' => env('PACS_STORE_HOST'),
        'port' => (int) env('PACS_STORE_PORT', 4242),
        'called_aet' => env('PACS_STORE_AET', 'ORTHANC'),
        'calling_aet' => env('PACS_STORE_CALLING_AET', 'EXCLIERAD'),
        'timeout' => (int) env('PACS_STORE_TIMEOUT', 120),
    ],

    // Raíz de las instituciones para UIDs propios (DCMTK usa la suya si queda vacía).
    'uid_root' => env('MEDIOS_UID_ROOT', ''),

    'disc' => [
        // Disco de Laravel donde se arman los trabajos (staging, ISO).
        'disk' => env('MEDIOS_DISC_DISK', 'local'),
        'dir' => 'medios/discos',
        // Cómo sale el disco: `descarga` (ISO para quemar en la estación, numeral 53) o `carpeta`
        // (carpeta vigilada de un robot de quemado y etiquetado, numeral 47).
        'publisher' => env('MEDIOS_DISC_PUBLISHER', 'descarga'),
        'hot_folder' => env('MEDIOS_DISC_HOT_FOLDER'),
        // Qué deja en la carpeta vigilada: `iso` (imagen lista) o `carpeta` (árbol de archivos).
        'hot_folder_payload' => env('MEDIOS_DISC_HOT_FOLDER_PAYLOAD', 'iso'),
        // Capacidad del medio en MB: 700 (CD) o 4480 (DVD de una capa). Más que esto se rechaza.
        'capacity_mb' => (int) env('MEDIOS_DISC_CAPACITY_MB', 4480),
        'max_studies' => 10,
        // Ancho de la imagen en baja resolución (miniatura) del visor del disco.
        'thumb_width' => 256,
        // Las ISO descargables se borran solas pasados estos días (rad:discos --limpiar).
        'keep_days' => (int) env('MEDIOS_DISC_KEEP_DAYS', 7),
        // Armar el disco al terminar la petición (en el proceso de PHP-FPM que la atendió). Con false solo lo arma
        // rad:discos (LaunchDaemon cada 60 s, docs/launchd/com.INSTANCIA.discos.plist): el armado sale de PHP-FPM.
        'build_in_request' => (bool) env('MEDIOS_DISC_ARMAR_EN_PETICION', true),
        // Discos que se arman a la vez en toda la instalación, y cuántos de la cola sigue armando quien termina.
        'parallel' => (int) env('MEDIOS_DISC_A_LA_VEZ', 1),
        'drain' => 5,
    ],

    'import' => [
        'dir' => 'medios/importaciones',
        'max_mb' => (int) env('MEDIOS_IMPORT_MAX_MB', 2048),
        'max_files' => 20000,
    ],

    // Reserva de disco: nada de lo que pidan los usuarios (importaciones, ZIP, discos, objetos del visor) deja
    // el disco del servidor con menos de esto libre. El servidor comparte disco con otros sistemas.
    'min_free_mb' => (int) env('MEDIOS_MIN_FREE_MB', 5120),

    // Tope de píxeles de una imagen que se decodifica con GD (imágenes del informe, capturas del visor, objetos no
    // DICOM): GD reserva todo el lienzo que declara la cabecera, fuera de memory_limit. Se revisa antes de
    // decodificar (App\Support\ImageGuard). 40 megapíxeles ≈ 160 MB de lienzo.
    'imagen_max_megapixeles' => (int) env('IMAGEN_MAX_MEGAPIXELES', 40),

    // Cuotas por persona y por instalación (App\Support\UsageLimits). Con el demo público encendido, las cuentas
    // demo usan además los topes de config/demo.php (`publico_limites`) y gana el menor.
    'quota' => [
        // Importaciones de medios abiertas (subiendo o analizadas, aún sin enviar).
        'import_open_per_user' => (int) env('MEDIOS_CUOTA_IMPORT_ABIERTAS', 5),
        'import_user_mb' => (int) env('MEDIOS_CUOTA_IMPORT_PERSONA_MB', 8192),
        'import_total_mb' => (int) env('MEDIOS_CUOTA_IMPORT_TOTAL_MB', 40960),
        // Una importación que no se envió se limpia pasadas estas horas (rad:medios-limpiar).
        'import_hours' => (int) env('MEDIOS_IMPORT_HORAS', 24),
        // Discos DICOM: pendientes o armándose, y MB de ISO listas para descargar.
        'disc_active_per_user' => (int) env('MEDIOS_CUOTA_DISCOS_PERSONA', 3),
        'disc_active_total' => (int) env('MEDIOS_CUOTA_DISCOS_TOTAL', 10),
        'disc_ready_user_mb' => (int) env('MEDIOS_CUOTA_ISO_PERSONA_MB', 20480),
        'disc_ready_total_mb' => (int) env('MEDIOS_CUOTA_ISO_TOTAL_MB', 102400),
        // Lo que el visor guarda por día (GSPS, KO y capturas).
        'viewer_user_mb_day' => (int) env('VIEWER_CUOTA_PERSONA_MB_DIA', 2048),
        'viewer_total_mb_day' => (int) env('VIEWER_CUOTA_TOTAL_MB_DIA', 20480),
    ],

    // ZIP DICOM subidos a un estudio («Adjuntar DICOM»), que el visor descomprime al abrirlos. Los topes se
    // cuentan sobre los bytes que de verdad salen, no sobre lo que declara el ZIP (se puede forjar).
    'zip' => [
        // Lo descomprimido: hasta `max_ratio` veces lo que pesa el ZIP, nunca menos de `min_mb` ni más de
        // `max_expanded_mb`.
        'max_ratio' => (int) env('DICOM_ZIP_MAX_RATIO', 20),
        'min_mb' => (int) env('DICOM_ZIP_MIN_MB', 64),
        'max_expanded_mb' => (int) env('DICOM_ZIP_MAX_EXPANDED_MB', 4096),
        'max_entries' => (int) env('DICOM_ZIP_MAX_ENTRIES', 20000),
        // Una sola entrada que se lee en memoria (miniaturas al subir).
        'max_entry_mb' => (int) env('DICOM_ZIP_MAX_ENTRY_MB', 256),
    ],

    'nondicom' => [
        // Carpeta de entrada para la integración con sistemas externos (rad:no-dicom --entrada).
        'inbox' => env('MEDIOS_NODICOM_INBOX'),
        'max_mb' => 512,
    ],
];
