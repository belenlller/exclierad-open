<?php

/*
 * Visor de imágenes (OHIF con la extensión propia de public/ohif/exclie): objetos DICOM que el visor guarda
 * (estados de presentación GSPS e imágenes clave KO, perfiles IHE CPI y KIN) e impresión en película.
 * Ver la nota de diseño interna.
 */
return [

    // Binarios de DCMTK (xml2dcm, dcmpschk, dsrdump, dcm2json, img2dcm, dcmpsprt, dcmprscu). Nativo, sin Docker.
    'dcmtk_bin' => env('DCMTK_BIN', '/opt/homebrew/bin'),

    // Escritura en Orthanc: un usuario distinto del de lectura (`services.pacs.user`), que solo se usa para
    // subir los GSPS y KO que crea el visor (POST /instances). Sin contraseña, la escritura queda apagada y el
    // visor lo dice; los estudios cargados como ZIP a la app guardan sus objetos en `local_objects_path`.
    'pacs_write' => [
        'user' => env('PACS_ORTHANC_WRITE_USER', ''),
        'password' => env('PACS_ORTHANC_WRITE_PASSWORD'),
    ],

    'local_objects_path' => env('VIEWER_LOCAL_OBJECTS_PATH', storage_path('app/private/viewer-objects')),

    // Impresora DICOM (Basic Grayscale Print Management, DCMTK dcmprscu). Sin AE, la película solo se compone y se
    // descarga. `film_sizes` limita lo que el visor puede pedir.
    'print' => [
        'ae_title' => env('DICOM_PRINTER_AE', ''),
        'host' => env('DICOM_PRINTER_HOST', ''),
        'port' => (int) env('DICOM_PRINTER_PORT', 0),
        'calling_ae' => env('DICOM_PRINT_CALLING_AE', 'EXCLIERAD'),
        'film_sizes' => ['14INX17IN', '14INX14IN', '11INX14IN', '10INX12IN', '8INX10IN'],
        'medium' => env('DICOM_PRINTER_MEDIUM', 'BLUE FILM'),
        'spool_path' => env('DICOM_PRINT_SPOOL', storage_path('app/private/dicom-print')),
    ],

    // Previos que el visor puede pedir de una vez.
    'max_priors' => 3,

    // Poco ancho de banda (cédula 62). El proxy DICOMweb pide a Orthanc los cuadros de imagen (WADO-RS
    // /frames) ya comprimidos con esta sintaxis de transferencia y el visor los decodifica en el navegador.
    // Vacío = como estén guardados (sin compresión casi siempre). Valores aceptados (App\Domain\Pacs\DicomWebProxy):
    //   1.2.840.10008.1.2.4.80  JPEG-LS sin pérdida (recomendado: diagnóstico intacto y varias veces menos bytes)
    //   1.2.840.10008.1.2.4.70  JPEG sin pérdida
    //   1.2.840.10008.1.2.4.81  JPEG-LS casi sin pérdida (con pérdida acotada; solo para consulta, no diagnóstico)
    //   1.2.840.10008.1.2.4.51  JPEG con pérdida de 12 bits (solo consulta)
    //   1.2.840.10008.1.2.4.50  JPEG con pérdida de 8 bits (solo consulta)
    //   1.2.840.10008.1.2.5     RLE sin pérdida
    // Orthanc transcodifica con DCMTK; JPEG 2000 y HTJ2K necesitan el plugin GDCM de Orthanc y no se aceptan aquí.
    'frames_transfer_syntax' => env('VIEWER_FRAMES_TRANSFER_SYNTAX', ''),

    // Poco ancho de banda (cédula 62): la metadata DICOMweb (JSON, cientos de KB por estudio) sale comprimida con
    // gzip cuando el navegador lo acepta. Útil si el nginx del sitio no comprime `application/dicom+json`.
    'gzip_metadata' => (bool) env('VIEWER_GZIP_METADATA', false),
];
