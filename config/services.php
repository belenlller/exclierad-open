<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // IA — Gemini. Cada instalación usa su propia key.
    // Llamada directa a la API de Gemini; el modelo por defecto por feature lo decide AiFeature.
    // En la nube la key viene de un secreto (Secret Manager) (no en el repo).
    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'timeout' => (int) env('GEMINI_TIMEOUT', 120),
    ],

    // Ilustración para paciente en mastografía (pestaña del estudio en Procedimientos). Usa la llave
    // de `gemini`. Al modelo va solo el recorte de la zona; si altera el tejido fuera de la zona más
    // que `drift_threshold` (diferencia media 0..1 en el anillo exterior), se reintenta una vez y
    // luego se rechaza. Calibración del umbral en App\Domain\Illustration\Services\IllustrationImaging.
    'illustration' => [
        'image_model' => env('ILLUSTRATION_IMAGE_MODEL', 'gemini-3-pro-image'),
        'temperature' => (float) env('ILLUSTRATION_TEMPERATURE', 0.3),
        'drift_threshold' => (float) env('ILLUSTRATION_DRIFT_THRESHOLD', 0.06),
        // Recorte: lado = 2 × margen × radio, con un mínimo en píxeles de la imagen de trabajo.
        'crop_margin' => (float) env('ILLUSTRATION_CROP_MARGIN', 2.0),
        'min_crop_px' => (int) env('ILLUSTRATION_MIN_CROP_PX', 192),
        'model_side' => (int) env('ILLUSTRATION_MODEL_SIDE', 1024),
        'work_max_side' => (int) env('ILLUSTRATION_WORK_MAX_SIDE', 2048),
        // Disco PRIVADO de los archivos (nunca `public`).
        'disk' => env('ILLUSTRATION_DISK', 'local'),
        // Segundos tras los que una etapa «en proceso» se da por interrumpida (la petición murió: recarga
        // de PHP-FPM, red). Se revisa al listar y al generar, sin cron. Una etapa tarda ~15 s.
        'processing_timeout' => (int) env('ILLUSTRATION_PROCESSING_TIMEOUT', 180),
        // Parte mínima de tejido dentro del círculo para llamar al modelo (la pantalla avisa desde 0.25).
        'min_tissue_fraction' => (float) env('ILLUSTRATION_MIN_TISSUE_FRACTION', 0.2),
        // Con la base en vivo (pacientes reales) no se manda ninguna imagen fuera mientras el responsable del producto no
        // lo autorice (plan del 2026-11-20: «con pacientes reales se decide aparte»).
        'allow_live_patients' => filter_var(env('ILLUSTRATION_ALLOW_LIVE_PATIENTS', false), FILTER_VALIDATE_BOOL),
    ],

    // Credencial de Google para Vertex (Claude en Vertex y MedGemma). En un servidor propio no hay
    // metadata server: ruta ABSOLUTA a la llave JSON de una cuenta de servicio con
    // roles/aiplatform.user (archivo 600 del usuario del servicio, fuera del repo). Vacío = metadata server
    // (Cloud Run). Ver App\Domain\Ai\Services\GoogleCloudToken.
    'google_cloud' => [
        'credentials' => env('GOOGLE_VERTEX_CREDENTIALS'),
    ],

    // MedGemma 1.5 (apoyo IA radiológico) en Vertex AI — endpoint dedicado del proyecto de Google Cloud configurado.
    // Token: GoogleCloudToken (llave de SA en el servidor o metadata server en Cloud Run).
    'medgemma' => [
        'project_id' => env('MEDGEMMA_PROJECT_ID'),
        'location' => env('MEDGEMMA_LOCATION', 'us-central1'),
        'endpoint_id' => env('MEDGEMMA_ENDPOINT_ID'),
        'dedicated_dns' => env('MEDGEMMA_DEDICATED_DNS'),
    ],

    // Stripe — recarga de créditos de IA. Inerte si los secretos están vacíos (recarga manual sigue OK).
    'stripe' => [
        'key' => env('STRIPE_KEY'),                       // publishable (frontend)
        'secret' => env('STRIPE_SECRET'),                 // secret (backend)
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'), // firma del webhook
    ],

    // Facturapi (CFDI 4.0). api_key = Secret Key de la organización (test sk_test_ / live sk_live_).
    // user_key = llave de cuenta (sk_user_) solo para administrar organizaciones / subir CSD.
    'facturapi' => [
        'api_key' => env('FACTURAPI_KEY'),
        'user_key' => env('FACTURAPI_USER_KEY'),
        'base_url' => env('FACTURAPI_BASE_URL', 'https://www.facturapi.io/v2'),
        'timeout' => (int) env('FACTURAPI_TIMEOUT', 60),
    ],

    // Token compartido con Cloud Scheduler para disparar tareas programadas (job de Retraso).
    'scheduler' => [
        'token' => env('SCHEDULER_TOKEN'),
    ],

    // Claude (Anthropic/Opus) — estructura el dictado en secciones. Igual que Exclie, la vía principal
    // es VERTEX AI (facturación GCP compartida; sin saldo de la API directa). La API directa queda como
    // fallback si hay key con saldo. En Cloud Run el token de Vertex sale de la SA (metadata server).
    // Proveedor que ESTRUCTURA el dictado en secciones: 'opus' (Claude, requiere cuota Vertex o saldo
    // Anthropic) o 'gemini' (Gemini Pro, respaldo). Por defecto 'opus': Opus 5.5 habilitado en Vertex global (2026-09-23).
    //
    // DICTATION_PROVIDER: 'cloud' (Gemini transcribe y Opus/Gemini estructura, cobra créditos) o 'local'
    // (whisper.cpp en el mismo servidor: la voz no sale del equipo, sin créditos y sin caer a la nube si
    // falla). Con 'local' la URL debe ser de loopback (127.0.0.1, ::1 o localhost). Ver docs/DICTADO_LOCAL.md.
    'dictation' => [
        'provider' => env('DICTATION_PROVIDER', 'cloud'),
        'structure_provider' => env('DICTATION_STRUCTURE_PROVIDER', 'opus'),
        'local' => [
            'url' => env('DICTATION_LOCAL_URL', 'http://127.0.0.1:8178'),
            // Por fragmento. Menor que el fastcgi_read_timeout de nginx (60 s) para responder antes que él.
            'timeout' => (int) env('DICTATION_LOCAL_TIMEOUT', 50),
            // ffmpeg nativo: webm/opus (Chrome), mp4/aac (Safari) u ogg → WAV 16 kHz mono por tubería.
            'ffmpeg' => env('DICTATION_FFMPEG', '/opt/homebrew/bin/ffmpeg'),
            // Prompt inicial de Whisper (vocabulario). Vacío = el de LocalDictationService::DEFAULT_PROMPT.
            'prompt' => env('DICTATION_LOCAL_PROMPT'),
        ],
    ],

    // Validación oficial de CURP contra RENAPO (proveedor Verificamex).
    'verificamex' => [
        'token' => env('VERIFICAMEX_TOKEN'),
        'base_url' => env('VERIFICAMEX_BASE_URL', 'https://api.verificamex.com'),
        // Demo: validación SIMULADA (formato + dígito verificador, sin llamar a RENAPO). En producción se
        // apaga y basta con VERIFICAMEX_TOKEN. Nunca encender con datos reales.
        'simulated' => (bool) env('VERIFICAMEX_SIMULADO', false),
    ],

    // PACS (Orthanc nativo, HTTP solo en 127.0.0.1). La app proxea su DICOMweb server-side (inyecta
    // la basic-auth) para que el visor OHIF renderice sin exponer credenciales. Ver
    // docs/portal-resultados.md. Sin PACS_ORTHANC_PASSWORD el proxy queda apagado.
    'pacs' => [
        'base_url' => env('PACS_ORTHANC_URL', 'http://127.0.0.1:8042'),
        'user' => env('PACS_ORTHANC_USER', ''),
        'password' => env('PACS_ORTHANC_PASSWORD'),
        // Enlace firmado (HMAC) del visor para el paciente: secreto compartido con el gateway nginx
        // (si se usa) y vida en segundos (tope duro de 1800 en App\Support\PacsViewerGrant).
        'viewer_secret' => env('PACS_VIEWER_SECRET'),
        'viewer_ttl' => (int) env('PACS_VIEWER_TTL', 900),
        // Adónde redirige el enlace firmado: el OHIF de la app (/ohif/viewer, por el proxy de Laravel)
        // o el visor detrás del gateway nginx `auth_request` (p. ej. /ohif-cr/viewer).
        'viewer_path' => env('PACS_VIEWER_PATH', '/ohif/viewer'),
        // Secreto que nginx manda a /pacs/authcheck (cabecera X-Authcheck-Secret). Sin él, la ruta responde 404:
        // solo sirve a un auth_request de nginx, nunca al navegador (revisión de seguridad 2.0, I8).
        'authcheck_secret' => env('PACS_AUTHCHECK_SECRET'),
        // COOP/COEP en el documento del visor (MPR y volumen en OHIF). Encender solo cuando nginx ya
        // los pone en los estáticos de /ohif (docs/PACS_NGINX.md).
        'viewer_isolation' => (bool) env('PACS_VIEWER_ISOLATION', false),
    ],

    'anthropic' => [
        'use_vertex' => filter_var(env('ANTHROPIC_USE_VERTEX', true), FILTER_VALIDATE_BOOL),
        'vertex_region' => env('ANTHROPIC_VERTEX_REGION', 'global'),
        'vertex_project' => env('ANTHROPIC_VERTEX_PROJECT', env('MEDGEMMA_PROJECT_ID')),
        'api_key' => env('ANTHROPIC_API_KEY'),
        'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com/v1'),
        'version' => env('ANTHROPIC_VERSION', '2023-06-01'),
        'dictation_model' => env('ANTHROPIC_DICTATION_MODEL', 'claude-opus-5-5'),
        'timeout' => (int) env('ANTHROPIC_TIMEOUT', 120),
    ],

];
