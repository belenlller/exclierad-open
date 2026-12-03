<?php

/*
|--------------------------------------------------------------------------
| Red de demostración (demos de prospectos en el servidor)
|--------------------------------------------------------------------------
|
| DEMO_RED=true enciende lo que solo existe en un demo público con la marca de un centro: la leyenda fija
| al pie, la página «Acerca de este demo» y los avisos de validación simulada. Apagado (por omisión) la
| app es una instalación normal: un cliente con datos reales nunca ve nada de esto.
|
*/

return [

    'red' => (bool) env('DEMO_RED', false),

    /*
    | Demo público (App\Support\PublicDemo): la instalación se abre a cualquier visitante por los accesos rápidos
    | sin contraseña, así que lo que las cuentas demo gastan en disco y CPU se acota a tamaños de demostración.
    | Lo que no esté aquí sigue con los topes de `medios.quota` (gana el menor). Apagado por omisión.
    | Revisión de seguridad 2.0, B2; la nota de diseño interna.
    */
    'publico' => (bool) env('DEMO_PUBLICO', false),

    /*
    | Administradores reales de la instalación con el demo público encendido: usuarios (`users.username`, no
    | correos) separados por coma. Solo ellos quedan fuera de los topes y del candado de configuración y
    | cuentas (DemoPublicoBloqueaConfiguracion); toda otra cuenta, demo o no, se trata como visitante. Vacía
    | por omisión. Una cuenta demo nunca cuenta como administrador real aunque esté aquí.
    */
    'publico_admins' => array_values(array_filter(array_map('trim', explode(',', (string) env('DEMO_PUBLICO_ADMINS', ''))))),

    'publico_limites' => [
        // Importación de CD/DVD: MB por importación (0 = apagada), una abierta por cuenta y 500 MB en total.
        'import_mb' => (int) env('DEMO_PUBLICO_IMPORT_MB', 50),
        'import_open_per_user' => 1,
        'import_user_mb' => (int) env('DEMO_PUBLICO_IMPORT_MB', 50),
        'import_total_mb' => (int) env('DEMO_PUBLICO_IMPORT_TOTAL_MB', 500),
        'import_hours' => 2,
        // Discos DICOM: tamaño de CD, uno a la vez por cuenta, dos en toda la instalación, ISO por 6 horas.
        'discs' => (bool) env('DEMO_PUBLICO_DISCOS', true),
        'disc_capacity_mb' => (int) env('DEMO_PUBLICO_DISCO_MB', 700),
        'disc_active_per_user' => 1,
        'disc_active_total' => 2,
        'disc_ready_user_mb' => 1400,
        'disc_ready_total_mb' => (int) env('DEMO_PUBLICO_ISO_TOTAL_MB', 4200),
        'disc_keep_hours' => 6,
        // Visor: GSPS, KO y capturas secundarias, en MB por día por cuenta, por IP y en toda la instalación. Las
        // capturas (reformateo, imagen digitalizada) son lo más pesado: van con tope de imágenes por serie y se
        // apagan con DEMO_PUBLICO_CAPTURAS=false. Los objetos que llegan al PACS del demo los retira demo:restablecer.
        'viewer_user_mb_day' => (int) env('DEMO_PUBLICO_VISOR_MB', 20),
        'viewer_ip_mb_day' => (int) env('DEMO_PUBLICO_VISOR_IP_MB', 10),
        'viewer_total_mb_day' => (int) env('DEMO_PUBLICO_VISOR_TOTAL_MB', 200),
        'viewer_captures' => (bool) env('DEMO_PUBLICO_CAPTURAS', true),
        'viewer_capture_images' => (int) env('DEMO_PUBLICO_CAPTURAS_IMAGENES', 40),
        // Lo que se sube fuera de medios y del visor (App\Support\UploadQuota): imágenes del editor de informes,
        // documentos del paciente, notas de voz, catálogos CIE, adjuntos del expediente y de la solicitud, PDF de
        // patología y objetos no DICOM. MB por día por cuenta (0 = apagado), por IP y en total.
        'archivos_mb_dia' => (int) env('DEMO_PUBLICO_ARCHIVOS_MB', 30),
        'archivos_ip_mb_dia' => (int) env('DEMO_PUBLICO_ARCHIVOS_IP_MB', 10),
        'archivos_total_mb_dia' => (int) env('DEMO_PUBLICO_ARCHIVOS_TOTAL_MB', 150),
        // Tope de un solo archivo: documentos del paciente (se leen enteros al convertirlos a HTML), objetos no
        // DICOM (sin video en el demo: ffmpeg ocuparía un proceso de PHP-FPM minutos) y lo demás.
        'documento_mb' => (int) env('DEMO_PUBLICO_DOCUMENTO_MB', 5),
        'nodicom_mb' => (int) env('DEMO_PUBLICO_NODICOM_MB', 10),
        'nodicom_video' => (bool) env('DEMO_PUBLICO_NODICOM_VIDEO', false),
        'archivo_mb' => 10,
        // «Adjuntar DICOM» a un estudio: MB por día por cuenta (0 = apagado), por IP y en total, tope de un ZIP y
        // cuánto se deja descomprimir (veces lo que pesa el ZIP y máximo absoluto, sobre medios.zip).
        'adjuntar_dicom_mb_dia' => (int) env('DEMO_PUBLICO_ADJUNTAR_DICOM_MB', 50),
        'adjuntar_dicom_ip_mb_dia' => (int) env('DEMO_PUBLICO_ADJUNTAR_DICOM_IP_MB', 25),
        'adjuntar_dicom_total_mb_dia' => (int) env('DEMO_PUBLICO_ADJUNTAR_DICOM_TOTAL_MB', 150),
        'adjuntar_dicom_archivo_mb' => (int) env('DEMO_PUBLICO_ADJUNTAR_DICOM_ARCHIVO_MB', 25),
        'zip_max_ratio' => (int) env('DEMO_PUBLICO_ZIP_RATIO', 6),
        'zip_max_expanded_mb' => (int) env('DEMO_PUBLICO_ZIP_MAX_MB', 200),
        'zip_max_entry_mb' => 64,
    ],

    /*
    | Limpieza periódica del demo público (demo:restablecer, App\Domain\Demo\DemoReset): regresa la base a la foto
    | base, borra lo que subieron los visitantes, vacía cachés y cuotas y retira del PACS del demo lo que no es de la
    | colección sembrada. Solo corre con DEMO_PUBLICO=true, con clinic_live apagado y si la base conectada es la que
    | nombra DEMO_RESTABLECER_BASE (vacía = nunca corre). Ver la nota de diseño interna.
    */
    'restablecer' => [
        // Horas entre limpiezas (0 = solo a mano). El aviso del sitio dice cuándo es la próxima.
        'horas' => (int) env('DEMO_RESTABLECER_HORAS', 24),
        // Nombre exacto de la base del demo (DB_DATABASE; en SQLite, el nombre del archivo).
        'base' => env('DEMO_RESTABLECER_BASE', ''),
        // Dónde vive la foto base (fuera de public/ y de git).
        'dir' => env('DEMO_RESTABLECER_DIR', storage_path('app/private/demo-base')),
        // Tablas que no entran a la foto, además de cuentas, sesiones, caché y cola (DemoSnapshot::EXCLUDED).
        'tablas_fuera' => array_values(array_filter(array_map('trim', explode(',', (string) env('DEMO_RESTABLECER_TABLAS_FUERA', ''))))),
        // Carpetas de subidas (relativas a storage/app/private o absolutas): se borra lo que no estaba en la foto.
        'carpetas' => ['studies', 'dicom-tmp', 'dicom-cache', 'documentos', 'expedientes', 'informes', 'colaboracion',
            'viewer-objects', 'viewer-tmp', 'medios', 'illustrations'],
        // Tablas de lo que generan los visitantes que se vacían en cada limpieza aunque no estén en la foto (una
        // tabla nacida después de capturarla no se restaura: DemoSnapshot no toca tablas nuevas). Si la foto ya la
        // trae, la restauración normal se encarga y esto no hace nada.
        'vaciar' => ['study_illustrations'],
        // Temporales (relativas a storage/): se borra lo que tenga más de 15 minutos.
        'temporales' => ['app/tmp', 'app/medios/tmp'],
        // PACS del demo: usuario propio con permiso de borrado (no el de lectura ni el de escritura del visor).
        'pacs' => [
            'url' => env('DEMO_PACS_URL', ''),
            'user' => env('DEMO_PACS_LIMPIEZA_USER', ''),
            'password' => env('DEMO_PACS_LIMPIEZA_PASSWORD', ''),
            // Nombre del Orthanc del demo (`Name` en su orthanc.json; lo da GET /system). Obligatorio para limpiar.
            'nombre' => env('DEMO_PACS_NOMBRE', ''),
            // Más estudios que esto por retirar en una limpieza = no es el PACS del demo: se niega.
            'max_estudios' => (int) env('DEMO_PACS_MAX_ESTUDIOS', 500),
        ],
    ],

    // Ilustración para paciente: StudyInstanceUID de la mastografía de demostración en el PACS del demo, para
    // DemoMammographySeeder. Por omisión el original de CMMD (datos-demo-dicom/07-mastografia-4-vistas); si el
    // Orthanc del demo la guarda re-etiquetada con otro UID, se pone aquí el de allá.
    'mastografia_uid' => env('DEMO_MASTOGRAFIA_UID', '1.3.6.1.4.1.14519.5.2.1.1239.1759.293447705219942264242626011294'),

    // Perfil con el que entra el botón «Entrar al demo» de la pantalla de acceso (clave de DemoAccess::PROFILES).
    'publico_perfil' => env('DEMO_PUBLICO_PERFIL', 'direccion'),

    /*
    | Nodo DICOM del demo público (App\Support\DemoDicomNode, la nota de diseño interna): datos de conexión que se
    | muestran al visitante en /demo/nodo-dicom. La recepción la hace el Orthanc del demo; aquí solo se anuncia.
    | Apagado por omisión: encender solo con el Orthanc y el cortafuegos ya configurados como dice el documento.
    */
    'nodo_dicom' => [
        'activo' => (bool) env('DEMO_NODO_DICOM', false),
        'host' => env('DEMO_NODO_DICOM_HOST', ''),
        'puerto' => (int) env('DEMO_NODO_DICOM_PUERTO', 0),
        'aet' => env('DEMO_NODO_DICOM_AET', 'EXCLIEDEMO'),
        // AE que debe usar la estación del visitante (vacío = cualquiera; ver docs para la lista blanca).
        'aet_llamante' => env('DEMO_NODO_DICOM_AET_LLAMANTE', ''),
        'tls' => (bool) env('DEMO_NODO_DICOM_TLS', false),
        'c_find' => (bool) env('DEMO_NODO_DICOM_CFIND', false),
        'c_move' => (bool) env('DEMO_NODO_DICOM_CMOVE', false),
        // Topes que aplica el Orthanc del demo (se anuncian aquí; los hace valer su configuración).
        'max_estudio_mb' => (int) env('DEMO_NODO_DICOM_MAX_ESTUDIO_MB', 200),
        'max_total_mb' => (int) env('DEMO_NODO_DICOM_MAX_TOTAL_MB', 2048),
    ],

    // Slug del centro (lo pone el archivo de variables del centro; ver App\Support\DemoCenters).
    'slug' => env('DEMO_SLUG', ''),

    // Correo para pedir que se retire el demo.
    'privacy_email' => env('DEMO_PRIVACY_EMAIL', 'privacidad@exclie.com'),

    // Fuentes públicas de donde salió la marca del centro (texto libre, separado por «|»).
    'sources' => env('DEMO_FUENTES', ''),

    // Portada de la red (lista de centros y escenarios). Vacío = sin enlace.
    'network_url' => env('DEMO_RED_URL', 'https://demo.exclie.com'),

    // Laboratorio del mismo centro (mixtos: imagen + laboratorio) en el demo del LIS. Vacío = sin enlace.
    'lab_url' => env('DEMO_LAB_URL', ''),

    // Créditos de las imágenes DICOM públicas: «colección|licencia|url» separados por «;».
    'dicom_credits' => env('DEMO_DICOM_CREDITOS', ''),

    // Tope de pacientes ficticios al azar que siembra DemoDataSeeder (volumen del demo).
    'volume_patients' => (int) env('DEMO_VOLUMEN_PACIENTES', 75),

    // Manifiesto de los estudios DICOM de la ciudad ficticia (StudyInstanceUID por paciente). Vacío =
    // los estudios de la ciudad se siembran sin imágenes.
    'ciudad_manifest' => env('DEMO_CIUDAD_ESTUDIOS', ''),

    // Personas, médicos y estudios ficticios compartidos por toda la red (mismas CURP en cada centro).
    'ciudad_json' => env('DEMO_CIUDAD_JSON', ''),

    // En qué centro se hizo cada estudio de la ciudad: «pac-01=centro-norte,pac-03=imagen-sur,…,*=rad». Las personas
    // existen en todos los centros, pero su estudio solo en el suyo (si no, la Bóveda vería la misma mastografía
    // en 20 centros). `*=<slug>` = centro que recibe todos (el demo neutral). Vacío = todos en todos.
    'ciudad_asignacion' => env('DEMO_CIUDAD_ASIGNACION', ''),

];
