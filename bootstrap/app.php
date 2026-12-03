<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        // Fuera del grupo `web` (sin sesión ni cookies): el monitoreo y el ícono del sitio.
        then: function () {
            Route::get('/up', [\App\Http\Controllers\SiteController::class, 'health'])->name('health');
            Route::get('/favicon.ico', [\App\Http\Controllers\SiteController::class, 'favicon'])->name('favicon');
            // Nodo FHIR R4 de la red de salud (servidor a servidor, Bearer; sin sesión ni CSRF). Apagado
            // salvo FHIR_ENABLED=true. Ver docs/NODO_FHIR.md.
            Route::prefix('fhir/r4')
                ->middleware(['fhir.headers', 'fhir.enabled'])
                ->group(base_path('routes/fhir.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Proxies de confianza: config/trustedproxy.php (solo la misma máquina; nginx es el borde).

        // Al frente de la pila global: las cabeceras de seguridad y la CSP salen también en las páginas de
        // error (rutas que no existen, 404 del host del portal, mantenimiento), y el nonce de la CSP existe
        // antes de pintar cualquier vista.
        $middleware->prepend([
            // HSTS, nosniff, anti-framing y Referrer-Policy (M-010); no pisa lo del portal.
            \App\Http\Middleware\SecurityHeaders::class,
            // Content-Security-Policy con nonce (M-4 del beta).
            \App\Http\Middleware\ContentSecurityPolicy::class,
        ]);

        // El host del portal (PORTAL_URL, p. ej. resultados.ejemplo.mx) sirve SOLO el portal; el resto de la app da 404 ahí.
        $middleware->append(\App\Http\Middleware\RestrictPortalHost::class);
        // Matriz 2, renglón 4: con PATIENT_PORTAL_ENABLED=false, el portal y la cuenta del paciente dan 404.
        $middleware->append(\App\Http\Middleware\BlockPatientPortal::class);

        // La cookie del visor lleva un enlace firmado (HMAC): no se cifra para que también la valide
        // el `auth_request` de nginx. No contiene secretos.
        $middleware->encryptCookies(except: [\App\Support\PacsViewerGrant::COOKIE]);

        $middleware->web(append: [
            // Base en vivo: cierra la sesión de una cuenta demo (antes de compartir props con Vue).
            \App\Http\Middleware\LogoutBlockedDemoAccount::class,
            // Cierra en su siguiente petición la sesión de una cuenta desactivada (local o del directorio LDAP).
            \App\Http\Middleware\LogoutInactiveAccount::class,
            // Matriz 2, renglones 5 y 8: sesión única por cuenta y contraseña vencida (App\Domain\Access\AccessPolicy).
            \App\Http\Middleware\EnforceSingleSession::class,
            \App\Http\Middleware\RequirePasswordChange::class,
            // BX-22: el Capturista solo da de alta; cualquier otra escritura, 403.
            \App\Http\Middleware\CapturistaSoloCaptura::class,
            // MF-04: las cuentas externas (Dependencia) solo consultan sus propios resultados.
            \App\Http\Middleware\CuentaExternaSoloConsulta::class,
            // Demo público: cuentas, permisos y configuración de la instalación, 403 para los visitantes.
            \App\Http\Middleware\DemoPublicoBloqueaConfiguracion::class,
            // Unidad activa del selector global: se fusiona como branch_id en cada GET (antes de
            // compartir props, para que la barra muestre la selección recién hecha).
            \App\Http\Middleware\ApplyActiveBranch::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
        ]);

        // Alias para gatear rutas que consumen IA por saldo de créditos.
        $middleware->alias([
            'ai.balance' => \App\Http\Middleware\CheckAiBalance::class,
            // Feature flag RIS/LIS: bloquea rutas DICOM/Worklist si está desactivado.
            'feature.worklist' => \App\Http\Middleware\EnsureWorklistEnabled::class,
            // Feature flag Quirófanos: bloquea catálogo de quirófanos + AgendaQX si está desactivado.
            'feature.quirofano' => \App\Http\Middleware\EnsureQuirofanoEnabled::class,
            // Feature flag Expediente Quirúrgico: bloquea notas/recetas Qx en /interpretations.
            'feature.expediente_qx' => \App\Http\Middleware\EnsureExpedienteQxEnabled::class,
            // Feature flag Inventario avanzado: bloquea proveedores/lotes/OC si está desactivado.
            'feature.inventario_avanzado' => \App\Http\Middleware\EnsureInventarioAvanzadoEnabled::class,
            // Feature flag Biopsias (por defecto encendido): 404 en todo el módulo si se apaga.
            'feature.biopsias' => \App\Http\Middleware\EnsureBiopsiasEnabled::class,
            // Bandera de instancia Hemodiálisis (FEATURE_HEMODIALISIS, apagada): 404 en todo el módulo.
            'feature.hemodialisis' => \App\Http\Middleware\EnsureHemodialisisEnabled::class,
            // Bandera de instancia Cliente frecuente (FEATURE_CLIENTE_FRECUENTE, encendida): 404 en /tarjetas.
            'feature.cliente_frecuente' => \App\Http\Middleware\EnsureClienteFrecuenteEnabled::class,
            // Interpretación radiológica (Procedimientos): 404 en un centro que no la tiene (hemodiálisis).
            'radiologia' => \App\Http\Middleware\EnsureRadiologyInterpretation::class,
            // Módulos por unidad: `branch.module:<módulo>` → 404 si está apagado en la unidad del usuario.
            'branch.module' => \App\Http\Middleware\EnsureBranchModule::class,
            // Ilustración para paciente en mastografía (encendida por omisión): 404 si se apaga.
            'feature.ilustracion' => \App\Http\Middleware\EnsureIlustracionEnabled::class,
            // Residente IA (apagado por omisión): 404 en su ruta si el interruptor de Configuración está apagado.
            'feature.residente' => \App\Http\Middleware\EnsureResidenteEnabled::class,
            // Control de vistas por usuario/rol: `view:<llave>` → 404 si el usuario no la tiene.
            'view' => \App\Http\Middleware\EnsureViewAllowed::class,
            // Capacidad por vista: `cap:<llave>,<crear|editar|eliminar>` → 403 si no la tiene.
            'cap' => \App\Http\Middleware\EnsureCapAllowed::class,
            // Portal del paciente: cabeceras noindex/no-store sobre páginas con PHI.
            'portal.secure' => \App\Http\Middleware\PortalSecurityHeaders::class,
            // Portal del paciente: cierra las sesiones de una cuenta abiertas antes de su primera prueba de correo.
            'portal.sesion' => \App\Http\Middleware\CierraSesionesAnterioresDelPortal::class,
            // Visor y DICOMweb: personal, cuenta del paciente o enlace firmado atado a un estudio.
            'imaging.access' => \App\Http\Middleware\AuthorizeImagingAccess::class,
            // Nodo FHIR: bandera FHIR_ENABLED, cabeceras noindex/no-store y Bearer de cliente con límite.
            'fhir.enabled' => \App\Http\Middleware\EnsureFhirEnabled::class,
            'fhir.headers' => \App\Http\Middleware\FhirResponseHeaders::class,
            'fhir.client' => \App\Http\Middleware\AuthenticateFhirClient::class,
        ]);

        // Sin interpretación radiológica en el centro, 404 parejo para todos los roles: antes que los gates.
        $middleware->prependToPriorityList(
            before: \Illuminate\Auth\Middleware\Authorize::class,
            prepend: \App\Http\Middleware\EnsureRadiologyInterpretation::class,
        );

        // Demo público: el candado corre después de autenticar y antes de resolver los modelos de la ruta,
        // así un id inexistente también da 403 y no delata qué existe.
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\DemoPublicoBloqueaConfiguracion::class,
        );

        // El webhook de Stripe llega sin token CSRF; se valida por firma en el controlador.
        $middleware->validateCsrfTokens(except: [
            'stripe/webhook',
            'tasks/*', // disparadores de Cloud Scheduler (protegidos por token compartido)
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Nodo FHIR: todo error sale como OperationOutcome (sin datos del paciente) y con noindex/no-store.
        // Va primero: los renderizadores se prueban en orden y el de 405 de abajo redirigiría al login.
        $exceptions->render(fn (\App\Domain\Fhir\FhirException $e) => $e->render());
        $exceptions->render(function (\Throwable $e, Request $request) {
            if (! $request->is('fhir', 'fhir/*')) {
                return null;
            }
            if ($e instanceof \Illuminate\Routing\Exceptions\InvalidSignatureException) {
                return \App\Domain\Fhir\FhirResponse::outcome(403, 'forbidden', 'El enlace firmado venció o no es válido.');
            }
            if ($e instanceof \Illuminate\Validation\ValidationException) {
                return \App\Domain\Fhir\FhirResponse::outcome(400, 'invalid', 'Parámetros inválidos.');
            }
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                $status = $e->getStatusCode();

                return \App\Domain\Fhir\FhirResponse::outcome($status, match ($status) {
                    401 => 'login', 403 => 'forbidden', 404 => 'not-found', 405 => 'not-supported', 429 => 'throttled', default => 'processing',
                }, $status === 404 ? 'Recurso no encontrado.' : 'No se pudo atender la petición.', $e->getHeaders());
            }

            return \App\Domain\Fhir\FhirResponse::outcome(500, 'exception', 'Error interno del nodo.');
        });

        // JSON cuando la petición lo espera (un `fetch` con Accept: application/json, p. ej. el alta
        // rápida de la Agenda): un 422 con los errores por campo, no un 302 que el navegador sigue en
        // silencio. Las visitas de Inertia (X-Inertia) conservan la redirección con errores de sesión.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*')
                || (! $request->hasHeader('X-Inertia') && $request->expectsJson()),
        );

        // Un GET a una ruta que solo existe por POST (p. ej. /studies) no delata la ruta con un 405 (m-10 del
        // beta): como cualquier página del personal sin sesión, vuelve al inicio (el login, o el portal en su
        // host; con sesión, el login reenvía al tablero). JSON: 404 sin la lista de métodos admitidos.
        // El 405 se lanza al buscar la ruta, antes de abrir la sesión: solo un usuario ya resuelto (pruebas,
        // API con token) conserva el 405 normal.
        $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request) {
            if ($request->user() !== null) {
                return null;
            }
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['message' => 'No encontrado.'], 404);
            }

            return \App\Support\PortalUrl::isPortalHost($request->getHost())
                ? redirect('/resultados')
                : redirect()->route('login');
        });
    })->create();

// Red de demostración: el host elige el centro y su archivo de variables (no hace nada sin
// DEMO_CENTROS_DIR). Ver App\Support\DemoCenters.
\App\Support\DemoCenters::select($app);

return $app;
