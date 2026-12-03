<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\WorklistController;
use App\Http\Controllers\PaymentController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Artisan;

// Tareas programadas disparadas por Cloud Scheduler. Sin sesión; protegidas por un token compartido
// (header X-Scheduler-Token). El job es idempotente. Excluidas de CSRF en bootstrap/app.php (tasks/*).
Route::post('/tasks/flag-overdue', function (\Illuminate\Http\Request $request) {
    $token = config('services.scheduler.token');
    abort_unless($token && hash_equals($token, (string) $request->header('X-Scheduler-Token')), 403);
    Artisan::call('studies:flag-overdue');
    return response()->json(['ok' => true, 'output' => trim(Artisan::output())]);
})->name('tasks.flag-overdue');

// Reset de gamificación de los residentes DEMO (para volver a mostrar el desbloqueo de logros en una
// demo). Token-protegido. Borra logros, stats y prácticas de los residentes demo (is_demo) → empiezan
// de cero. Nunca con la base en vivo (clinic_live).
Route::post('/tasks/reset-resident-gamification', function (\Illuminate\Http\Request $request) {
    $token = config('services.scheduler.token');
    abort_unless($token && hash_equals($token, (string) $request->header('X-Scheduler-Token')), 403);
    abort_if(\App\Support\DemoAccess::clinicLive(), 404);

    $ids = \App\Models\User::where('is_demo', true)
        ->where('role', \App\Enums\UserRole::RADIOLOGO_RESIDENTE)->pluck('id');
    $logros = \App\Models\UserAchievement::whereIn('user_id', $ids)->delete();
    \App\Models\ResidentStat::whereIn('user_id', $ids)->delete();
    $practicas = \App\Models\Interpretation::whereIn('user_id', $ids)->where('kind', 'practica')->delete();

    return response()->json(['ok' => true, 'residentes' => $ids->count(), 'logros_borrados' => $logros, 'practicas_borradas' => $practicas]);
})->name('tasks.reset-resident-gamification');

// ── Caja (feat/caja): cierre automático de los cortes del día (23:59, Cloud Scheduler) ──────────
// Mismo candado que flag-overdue (token compartido). Idempotente: un corte cerrado no se toca.
Route::post('/tasks/close-cash-cuts', function (\Illuminate\Http\Request $request) {
    $token = config('services.scheduler.token');
    abort_unless($token && hash_equals($token, (string) $request->header('X-Scheduler-Token')), 403);
    Artisan::call('caja:cerrar-cortes');
    return response()->json(['ok' => true, 'output' => trim(Artisan::output())]);
})->name('tasks.close-cash-cuts');

// Authentication Routes
// Red de demostración (DEMO_RED): «Acerca de este demo», pública y sin sesión. 404 en una instalación real.
Route::get('/acerca-del-demo', \App\Http\Controllers\DemoAboutController::class)->name('demo.about');
// Demo público (DEMO_PUBLICO): créditos de las imágenes y estado del aviso para el visor; públicos y sin sesión.
// 404 (créditos) o {activo: false} (estado) fuera del demo. Ver la nota de diseño interna.
Route::get('/creditos-imagenes', [\App\Http\Controllers\DemoPublicoController::class, 'credits'])->name('demo.credits');
Route::get('/demo/estado', [\App\Http\Controllers\DemoPublicoController::class, 'state'])->middleware('throttle:60,1,demo-state')->name('demo.state');

Route::get('/', [AuthController::class, 'showLoginForm'])->name('login');
Route::get('/login', [AuthController::class, 'showLoginForm']);
// 5 por minuto por usuario e IP y 60 por IP (limitador `login` en AppServiceProvider, C-5).
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
// Acceso rápido de demostración: el servidor resuelve la cuenta demo del perfil (DemoAccess).
// 404 con la base en vivo o con los accesos apagados; throttle contra abuso.
Route::post('/demo-login', [\App\Http\Controllers\DemoLoginController::class, 'store'])
    ->middleware(['guest', 'throttle:10,1,demo-login'])->name('demo-login');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

// Recuperación de contraseña (password broker nativo). POSTs con throttle:6,1
// contra enumeración/abuso; la respuesta de solicitud es siempre neutra.
Route::middleware('guest')->group(function () {
    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])
        ->middleware('throttle:6,1,password-email')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'reset'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])
        ->middleware('throttle:6,1,password-update')->name('password.update');
});

// Protected Routes (Required Auth middleware)
Route::middleware(['auth'])->group(function () {
    // Demo público: datos de conexión del nodo DICOM del demo y lo que ha llegado (la nota de diseño interna). 404 apagado.
    Route::get('/demo/nodo-dicom', [\App\Http\Controllers\DemoPublicoController::class, 'dicomNode'])->name('demo.dicom-node');

    // Selector global de unidad (barra superior): guarda la unidad activa en sesión.
    Route::post('/ui/unidad-activa', \App\Http\Controllers\ActiveBranchController::class)->name('ui.active-branch');

    // Worklist Dashboard — C-2: matriz de la nota de diseño interna §4
    Route::middleware(['can:ver-worklist', 'branch.module:worklist'])->group(function () {
        Route::get('/main', [WorklistController::class, 'index'])->name('worklist')->middleware('view:menu.worklist');
        Route::post('/studies', [WorklistController::class, 'store'])->name('studies.store')->middleware(['can:operar-worklist', 'cap:menu.worklist,crear']);
        // GUARDAR de recepción (8→1, paciente en el edificio) y entrega (3→4 + a quién)
        Route::put('/studies/{id}', [WorklistController::class, 'update'])->middleware(['can:operar-worklist', 'can:editar','cap:menu.worklist,editar'])->name('studies.update');
        Route::post('/studies/{id}/deliver', [WorklistController::class, 'deliver'])->middleware('can:entregar-resultados')->name('studies.deliver');
        // Enlace tokenizado de resultados para compartir por WhatsApp desde la entrega (JSON).
        Route::get('/studies/{id}/result-link', [WorklistController::class, 'resultLink'])->middleware('can:entregar-resultados')->name('studies.result-link');
    });
    
    // Autocompletes. El de pacientes pide el permiso de las pantallas que agendan o registran (lo revisa el
    // controlador: son varios gates) y devuelve solo lo que esas pantallas leen.
    Route::get('/patients/autocomplete', [WorklistController::class, 'autocompletePatientsToSchedule'])->name('patients.autocomplete');
    Route::get('/doctors/autocomplete', [WorklistController::class, 'autocompleteDoctors'])->name('doctors.autocomplete');
    
    // POS Checkout — C-2: solo quien cobra (admin/administrativo/capturista)
    Route::post('/payments', [PaymentController::class, 'store'])->middleware(['can:cobrar', 'branch.module:caja'])->name('payments.store');

    // Nota de venta / recibo imprimible de un pago
    // (solo quien cobra: el técnico no ve dinero, paridad 2026-10-24)
    Route::get('/payments/{id}/receipt', [PaymentController::class, 'receipt'])->middleware(['can:cobrar', 'branch.module:caja'])->name('payments.receipt');

    // Facturación CFDI — Recepción/Administración facturan (C-2).
    Route::middleware(['can:facturar', 'branch.module:caja'])->group(function () {
        Route::get('/facturas', [\App\Http\Controllers\InvoiceController::class, 'index'])->name('invoices.index')->middleware('view:menu.facturacion');
        Route::get('/clients', [\App\Http\Controllers\ClientController::class, 'index'])->name('clients.index');
        Route::post('/clients', [\App\Http\Controllers\ClientController::class, 'store'])->name('clients.store');
        Route::put('/clients/{client}', [\App\Http\Controllers\ClientController::class, 'update'])->middleware('can:editar')->name('clients.update');
        Route::post('/facturas/normal', [\App\Http\Controllers\InvoiceController::class, 'storeNormal'])->name('invoices.normal')->middleware('cap:menu.facturacion,crear');
        Route::get('/facturas/concentradora/pendientes', [\App\Http\Controllers\InvoiceController::class, 'pendingByPayer'])->name('invoices.pending');
        Route::post('/facturas/concentradora', [\App\Http\Controllers\InvoiceController::class, 'storeConcentradora'])->name('invoices.concentradora')->middleware('cap:menu.facturacion,crear');
        // Factura global de Público en General (cobros pagados sin factura, del día).
        Route::get('/facturas/global/pendientes', [\App\Http\Controllers\InvoiceController::class, 'globalPending'])->name('invoices.global.pending');
        Route::post('/facturas/global', [\App\Http\Controllers\InvoiceController::class, 'storeGlobal'])->name('invoices.global');
        Route::post('/facturas/{invoice}/cancelar', [\App\Http\Controllers\InvoiceController::class, 'cancel'])->name('invoices.cancel');
        Route::get('/facturas/{invoice}/pdf', [\App\Http\Controllers\InvoiceController::class, 'downloadPdf'])->name('invoices.pdf');
        Route::get('/facturas/{invoice}/xml', [\App\Http\Controllers\InvoiceController::class, 'downloadXml'])->name('invoices.xml');
        Route::post('/facturas/{invoice}/email', [\App\Http\Controllers\InvoiceController::class, 'email'])->name('invoices.email');
    });

    // Configuración de facturación (emisores/CSD autoservicio, motivos de descuento) — Admin/Administrativo.
    Route::middleware('can:gestionar-facturacion')->group(function () {
        Route::get('/emisores', [\App\Http\Controllers\EmisorController::class, 'index'])->name('emisores.index')->middleware('view:menu.config_facturacion');
        Route::put('/emisores/{emisor}', [\App\Http\Controllers\EmisorController::class, 'update'])->middleware(['can:editar','cap:menu.config_facturacion,editar'])->name('emisores.update');
        Route::post('/emisores/{emisor}/csd', [\App\Http\Controllers\EmisorController::class, 'uploadCsd'])->name('emisores.csd')->middleware('cap:menu.config_facturacion,editar');
        Route::get('/discount-reasons', [\App\Http\Controllers\DiscountReasonController::class, 'index'])->name('discount-reasons.index');
        Route::post('/discount-reasons', [\App\Http\Controllers\DiscountReasonController::class, 'store'])->name('discount-reasons.store');
        Route::put('/discount-reasons/{discountReason}', [\App\Http\Controllers\DiscountReasonController::class, 'update'])->middleware('can:editar')->name('discount-reasons.update');
        Route::delete('/discount-reasons/{discountReason}', [\App\Http\Controllers\DiscountReasonController::class, 'destroy'])->middleware('can:eliminar')->name('discount-reasons.destroy');
    });

    // Dashboard & KPIs
    Route::get('/dashboard', [\App\Http\Controllers\DashboardController::class, 'index'])->name('dashboard');
    // Tablero modular: preferencia del usuario + defaults por rol (admin).
    Route::post('/dashboard/widgets', [\App\Http\Controllers\DashboardController::class, 'saveWidgets'])->name('dashboard.widgets');
    Route::post('/dashboard/widgets/reset', [\App\Http\Controllers\DashboardController::class, 'resetWidgets'])->name('dashboard.widgets.reset');
    Route::post('/configuracion/dashboard-defaults', [\App\Http\Controllers\DashboardController::class, 'saveRoleDefaults'])->name('dashboard.role-defaults');

    // Pacientes fijados por-usuario (M-006). Atajo omnipresente del layout raíz.
    // Gate `fijar-pacientes` = quién puede fijar; ownership (Policy) = sobre qué pin.
    Route::middleware('can:fijar-pacientes')->group(function () {
        Route::get('/pinned-patients', [\App\Http\Controllers\PinnedPatientController::class, 'index'])->name('pinned-patients.index');
        Route::post('/pinned-patients/{patient}', [\App\Http\Controllers\PinnedPatientController::class, 'store'])->name('pinned-patients.store');
        Route::patch('/pinned-patients/{pinnedPatient}', [\App\Http\Controllers\PinnedPatientController::class, 'update'])->name('pinned-patients.update');
        Route::delete('/pinned-patients/{pinnedPatient}', [\App\Http\Controllers\PinnedPatientController::class, 'destroy'])->name('pinned-patients.destroy');
    });

    // Configuración: zona de usuario (correo/contraseña/rol), región y ajustes del sistema.
    // La página es visible para todo autenticado; región y sistema solo los edita el admin.
    Route::get('/configuracion', [\App\Http\Controllers\SettingsController::class, 'index'])->name('settings.index');
    Route::put('/configuracion/perfil', [\App\Http\Controllers\SettingsController::class, 'updateProfile'])->name('settings.profile');
    // Firma digitalizada propia (MF-01) y su vista previa autenticada (dueño o quien gestiona cuentas).
    Route::post('/configuracion/firma', [\App\Http\Controllers\SettingsController::class, 'updateSignature'])->name('settings.signature');
    Route::delete('/configuracion/firma', [\App\Http\Controllers\SettingsController::class, 'destroySignature'])->name('settings.signature.destroy');
    Route::get('/usuarios/{id}/firma', [\App\Http\Controllers\SettingsController::class, 'showSignature'])->whereNumber('id')->name('users.signature.show');
    Route::put('/configuracion/contrasena', [\App\Http\Controllers\SettingsController::class, 'updatePassword'])->name('settings.password');
    Route::put('/configuracion/region', [\App\Http\Controllers\SettingsController::class, 'updateRegion'])->name('settings.region');
    Route::put('/configuracion/sistema', [\App\Http\Controllers\SettingsController::class, 'updateSystem'])->name('settings.system');
    Route::put('/configuracion/procedimientos', [\App\Http\Controllers\SettingsController::class, 'updateProcedures'])->name('settings.procedures');
    // Biopsias: interruptor del módulo (solo admin; fuera de feature.biopsias para poder reencenderlo).
    Route::put('/configuracion/biopsias', [\App\Http\Controllers\SettingsController::class, 'updateBiopsias'])->name('settings.biopsias');
    // Ilustración para paciente (mastografía): interruptor propio, encendido por omisión. Solo admin.
    Route::put('/configuracion/ilustracion-mastografia', [\App\Http\Controllers\SettingsController::class, 'updateIlustracion'])->name('settings.ilustracion');
    // Modo demostración vs. base en vivo (clinic_live) y accesos rápidos — solo admin, con confirmación.
    Route::put('/configuracion/demo', [\App\Http\Controllers\SettingsController::class, 'updateDemo'])->name('settings.demo');
    // Bitácora (PA-09): consulta de solo lectura de audit_log por fechas, módulo y usuario. Solo Admin.
    Route::get('/bitacora', [\App\Http\Controllers\AuditLogController::class, 'index'])->middleware(['can:es-admin', 'view:menu.bitacora'])->name('audit.index');

    // Empresa + Usuarios y permisos (solo admin; el controlador valida).
    Route::post('/configuracion/empresa', [\App\Http\Controllers\SettingsController::class, 'updateCompany'])->name('settings.company');
    // Datos sanitarios COFEPRIS por sede (pestaña Empresa); mismas columnas que Catálogos › Unidades.
    Route::put('/configuracion/datos-sanitarios/{branch}', [\App\Http\Controllers\SanitaryDataController::class, 'update'])
        ->whereNumber('branch')->middleware('can:gestionar-datos-sanitarios')->name('settings.sanitary');
    Route::post('/configuracion/usuarios', [\App\Http\Controllers\SettingsController::class, 'storeUser'])->name('settings.users.store');
    Route::put('/configuracion/usuarios/{id}/permisos', [\App\Http\Controllers\SettingsController::class, 'saveUserPermissions'])->name('settings.users.permissions');
    Route::put('/configuracion/roles/permisos', [\App\Http\Controllers\SettingsController::class, 'saveRolePermissions'])->name('settings.roles.permissions');
    // Directorio LDAP o AD (numerales 4 y 74, docs/LDAP.md): estado, mapeo de grupos, prueba y sincronización. Solo Admin.
    Route::middleware('can:es-admin')->prefix('/configuracion/directorio')->group(function () {
        $dc = \App\Http\Controllers\DirectorySettingsController::class;
        Route::get('/', [$dc, 'index'])->name('settings.directory');
        Route::post('/mapeos', [$dc, 'storeMapping'])->name('settings.directory.mappings.store');
        Route::delete('/mapeos/{id}', [$dc, 'destroyMapping'])->whereNumber('id')->name('settings.directory.mappings.destroy');
        Route::post('/probar', [$dc, 'test'])->middleware('throttle:10,1,settings-directory-test')->name('settings.directory.test');
        Route::post('/sincronizar', [$dc, 'sync'])->middleware('throttle:5,1,settings-directory-sync')->name('settings.directory.sync');
    });

    // Procedimientos (ex-Interpretaciones — multimodal: la interpretación radiológica
    // es un tipo de procedimiento; cirugía es otro) — C-2: matriz de pantalla.
    // 'radiologia': la bandeja, el editor y su captura no existen en hemodiálisis (404); sus PDF y la
    // cancelación del estudio, sí.
    Route::get('/procedimientos', [\App\Http\Controllers\InterpretationController::class, 'index'])->middleware(['can:consultar-interpretaciones', 'branch.module:interpretacion'])->middleware('radiologia')->name('procedures.index');
    Route::get('/interpretations', [\App\Http\Controllers\InterpretationController::class, 'index'])->middleware(['can:consultar-interpretaciones', 'branch.module:interpretacion'])->middleware('radiologia')->name('interpretations.index')->middleware('view:menu.interpretaciones');
    Route::get('/main/estudios', [\App\Http\Controllers\InterpretationController::class, 'index'])->middleware(['can:consultar-interpretaciones', 'branch.module:interpretacion'])->middleware('radiologia')->name('interpretations.legacy');
    // Hospital Escuela F1: catálogo CIE + plantillas de reporte.
    // Autocomplete de pacientes (Meilisearch) para la bandeja médica — reusa el de recepción.
    Route::get('/interpretations/patients/search', [WorklistController::class, 'autocompletePatients'])->middleware('can:consultar-interpretaciones')->name('interpretations.patients-search');
    Route::get('/medical-catalogs/search', [\App\Http\Controllers\MedicalCatalogController::class, 'search'])->middleware('can:ver-interpretaciones')->name('medical-catalogs.search');
    Route::post('/medical-catalogs', [\App\Http\Controllers\MedicalCatalogController::class, 'store'])->middleware('can:escribir-interpretacion')->name('medical-catalogs.store');
    Route::get('/report-templates', [\App\Http\Controllers\ReportTemplateController::class, 'index'])->middleware('can:ver-interpretaciones')->middleware('radiologia')->name('report-templates.index');
    Route::post('/report-templates', [\App\Http\Controllers\ReportTemplateController::class, 'store'])->middleware('can:escribir-interpretacion')->middleware('radiologia')->name('report-templates.store');
    Route::delete('/report-templates/{id}', [\App\Http\Controllers\ReportTemplateController::class, 'destroy'])->middleware('can:escribir-interpretacion')->middleware('radiologia')->name('report-templates.destroy');
    Route::post('/interpretations', [\App\Http\Controllers\InterpretationController::class, 'store'])->middleware(['can:escribir-interpretacion', 'branch.module:interpretacion'])->middleware('radiologia')->name('interpretations.store');
    // PA-14: texto preliminar del técnico o Recepción (no se aprueba ni sale en el PDF).
    Route::post('/interpretations/preliminar', [\App\Http\Controllers\InterpretationController::class, 'storePreliminary'])->middleware(['can:escribir-preliminar', 'branch.module:interpretacion'])->middleware('radiologia')->name('interpretations.preliminary');
    Route::post('/interpretations/{id}/approve', [\App\Http\Controllers\InterpretationController::class, 'approve'])->middleware(['can:aprobar-interpretacion', 'branch.module:interpretacion'])->middleware('radiologia')->name('interpretations.approve');
    // Máquina de estados: el médico abre el estudio → AGENDADO→EN_PROCESO (silencioso, 204).
    Route::post('/studies/{study}/open', [\App\Http\Controllers\InterpretationController::class, 'open'])->middleware('can:ver-interpretaciones')->middleware('radiologia')->name('studies.open');
    // Cancelar estudio con motivo (admin/administrativo/recepción/técnico).
    Route::post('/studies/{study}/cancel', [\App\Http\Controllers\InterpretationController::class, 'cancel'])->middleware('can:cancelar-estudio')->name('studies.cancel');
    // Hospital Escuela: el maestro califica (0-100) la práctica del residente (doble interpretación).
    Route::post('/interpretations/{id}/grade', [\App\Http\Controllers\InterpretationController::class, 'grade'])->middleware('can:gestionar-docencia')->middleware('radiologia')->name('interpretations.grade');
    // H-004: PDF con gate de perfil (InterpretationPolicy::view y StudyPolicy::viewResults refuerzan en el
    // controlador). Recepción lo consulta para imprimir y entregar en mostrador (solo lo aprobado).
    Route::get('/interpretations/{id}/pdf', [\App\Http\Controllers\InterpretationController::class, 'showPdf'])->middleware('can:consultar-interpretaciones')->name('interpretations.pdf');
    // Estudio con varios servicios: un PDF con el reporte vigente de cada uno (y su firma).
    Route::get('/studies/{study}/interpretations/pdf', [\App\Http\Controllers\InterpretationController::class, 'showStudyPdf'])->middleware('can:consultar-interpretaciones')->name('studies.interpretations.pdf');
    // PA-08: etiqueta del sobre y carátula del CD de un estudio aprobado (StudyPolicy::viewResults en el controlador).
    Route::get('/studies/{study}/etiqueta-sobre.pdf', [\App\Http\Controllers\StudyLabelController::class, 'envelope'])->whereNumber('study')->middleware('can:consultar-interpretaciones')->name('studies.label.envelope');
    Route::get('/studies/{study}/caratula-cd.pdf', [\App\Http\Controllers\StudyLabelController::class, 'cdCover'])->whereNumber('study')->middleware('can:consultar-interpretaciones')->name('studies.label.cd');
    // Envío del PDF de resultados al correo del paciente (solo reportes aprobados; queda en audit_log)
    Route::post('/interpretations/{id}/email', [\App\Http\Controllers\InterpretationController::class, 'sendEmail'])->middleware('can:consultar-interpretaciones')->name('interpretations.email');

    // IA del módulo de interpretaciones (dictado por voz; más adelante apoyo IA, residente). JSON.
    // 'ai.balance:dictation': el dictado local (DICTATION_PROVIDER=local) no consume créditos.
    Route::post('/interpretations/dictate', [\App\Http\Controllers\InterpretationAiController::class, 'dictate'])
        ->middleware(['can:apoyo-radiologia', 'ai.balance:dictation'])->middleware('radiologia')->name('interpretations.dictate');
    // Dictado en vivo con el proveedor local: fragmentos de hasta 30 s y la estructura al final. Sin
    // créditos; 40 peticiones por minuto por usuario (un dictado normal manda 2 a 6).
    Route::post('/interpretations/dictate/segment', [\App\Http\Controllers\InterpretationAiController::class, 'dictateSegment'])
        ->middleware(['can:apoyo-radiologia', 'throttle:40,1,interpretations-dictate-segment'])->middleware('radiologia')->name('interpretations.dictate.segment');
    Route::post('/interpretations/dictate/structure', [\App\Http\Controllers\InterpretationAiController::class, 'dictateStructure'])
        ->middleware(['can:apoyo-radiologia', 'throttle:40,1,interpretations-dictate-structure'])->middleware('radiologia')->name('interpretations.dictate.structure');
    // Con el interruptor «Residente IA» apagado, 404 antes de revisar saldo o llamar al proveedor. Como las demás
    // rutas de Procedimientos, pide además el módulo de interpretación en la unidad de la persona y la pestaña
    // `proc.residente` (la misma regla con la que la pantalla la muestra; una plantilla u override que la quita
    // también cierra la ruta), todo antes de `ai.balance`.
    Route::post('/interpretations/resident-chat', [\App\Http\Controllers\InterpretationAiController::class, 'residentChat'])
        ->middleware(['feature.residente', 'can:ver-interpretaciones', 'branch.module:interpretacion', 'view:proc.residente', 'ai.balance'])->middleware('radiologia')->name('interpretations.resident-chat');

    // Hospital Escuela — Docencia (programa Residentes Aplicados, tablero, gamificación).
    Route::get('/docencia', [\App\Http\Controllers\DocenciaController::class, 'index'])
        ->middleware(['can:ver-docencia', 'view:menu.docencia'])->name('docencia.index');
    Route::post('/docencia/enroll', [\App\Http\Controllers\DocenciaController::class, 'enroll'])
        ->middleware('can:gestionar-docencia')->name('docencia.enroll');
    // Reinicio de gamificación de residentes DEMO (solo cuentas is_demo; valida en el controlador).
    Route::post('/docencia/reset-gamification', [\App\Http\Controllers\DocenciaController::class, 'resetGamification'])
        ->middleware('can:ver-docencia')->name('docencia.reset-gamification');
    Route::post('/docencia/{userId}/unenroll', [\App\Http\Controllers\DocenciaController::class, 'unenroll'])
        ->middleware('can:gestionar-docencia')->name('docencia.unenroll');
    Route::get('/docencia/{userId}/cuadro-de-honor', [\App\Http\Controllers\DocenciaController::class, 'honorRoll'])
        ->middleware('can:ver-docencia')->name('docencia.honor-roll');

    // Imágenes DICOM del estudio (subir ZIP → GCS + PNG, listar, servir para el visor)
    Route::get('/studies/{study}/dicom', [\App\Http\Controllers\DicomImageController::class, 'index'])
        ->middleware('can:ver-interpretaciones')->name('studies.dicom.index');
    Route::post('/studies/{study}/dicom', [\App\Http\Controllers\DicomImageController::class, 'upload'])
        ->middleware('can:apoyo-radiologia')->name('studies.dicom.upload');
    // Subida por partes (chunked) para DICOM grandes (hasta 2 GB)
    Route::post('/studies/{study}/dicom/init', [\App\Http\Controllers\DicomImageController::class, 'initUpload'])
        ->middleware('can:apoyo-radiologia')->name('studies.dicom.init');
    Route::post('/studies/{study}/dicom/chunk', [\App\Http\Controllers\DicomImageController::class, 'uploadChunk'])
        ->middleware('can:apoyo-radiologia')->name('studies.dicom.chunk');
    Route::post('/studies/{study}/dicom/complete', [\App\Http\Controllers\DicomImageController::class, 'completeUpload'])
        ->middleware('can:apoyo-radiologia')->name('studies.dicom.complete');
    // Importar desde PACS ONLINE (Eva/Eden): guarda solo el enlace web al visor externo
    Route::post('/studies/{study}/dicom/pacs', [\App\Http\Controllers\DicomImageController::class, 'importPacs'])
        ->middleware('can:apoyo-radiologia')->name('studies.dicom.pacs');
    // Vincular el estudio a su StudyInstanceUID en el PACS Exclie (visor OHIF embebido)
    Route::post('/studies/{study}/dicom/pacs-uid', [\App\Http\Controllers\DicomImageController::class, 'linkPacsUid'])
        ->middleware('can:apoyo-radiologia')->name('studies.dicom.pacs-uid');
    // Materializar cortes PNG del PACS para el Apoyo IA (MedGemma) sin subir ZIP
    Route::post('/studies/{study}/dicom/pacs-prepare', [\App\Http\Controllers\DicomImageController::class, 'pacsPrepare'])
        ->middleware('can:apoyo-radiologia')->name('studies.dicom.pacs-prepare');
    // PACS (Orthanc) para el personal: «Ver imágenes», expediente radiológico con comparativos y miniaturas.
    Route::middleware('can:ver-imagenes')->prefix('imagenes')->name('imagenes.')->group(function () {
        $pi = \App\Http\Controllers\PacsImagingController::class;
        Route::get('/estudios/{study}', [$pi, 'info'])->name('info');
        Route::get('/estudios/{study}/ver', [$pi, 'open'])->name('ver');
        Route::get('/expediente/{patient}', [$pi, 'expediente'])->whereNumber('patient')->name('expediente');
        Route::get('/expediente/{patient}/abrir', [$pi, 'compare'])->whereNumber('patient')->name('comparar');
        Route::get('/miniatura/{pacsStudy}', [$pi, 'thumbnail'])->middleware('throttle:240,1,miniatura')->name('miniatura');
    });
    // Médico referente (numerales 14 y 66): imágenes de los estudios que él envió, con su permiso propio
    // (`ver-imagenes-referente`, apagado por omisión) y sus rutas, aparte de las del personal. El
    // administrador lo enciende para el centro y lo retira por médico (Configuración › Sistema).
    Route::middleware('can:ver-imagenes-referente')->prefix('referente/imagenes')->name('referente.imagenes.')->group(function () {
        $ri = \App\Http\Controllers\Referente\ReferrerImagingController::class;
        Route::get('/estudios/{study}', [$ri, 'info'])->name('info');
        Route::get('/estudios/{study}/ver', [$ri, 'open'])->name('ver');
        Route::get('/expediente/{patient}', [$ri, 'expediente'])->whereNumber('patient')->name('expediente');
        Route::get('/expediente/{patient}/abrir', [$ri, 'compare'])->whereNumber('patient')->name('comparar');
        Route::get('/miniatura/{pacsStudy}', [$ri, 'thumbnail'])->middleware('throttle:240,1,miniatura-referente')->name('miniatura');
    });
    Route::middleware('can:es-admin')->group(function () {
        $rs = \App\Http\Controllers\Referente\ReferrerImagingSettingsController::class;
        Route::put('/configuracion/referente-imagenes', [$rs, 'center'])->name('settings.referrer-imaging');
        Route::put('/configuracion/usuarios/{user}/referente-imagenes', [$rs, 'user'])->whereNumber('user')->name('settings.users.referrer-imaging');
    });
    // Bandeja de ligado PACS: lo dudoso o sin coincidencia de `rad:pacs-ligar`.
    Route::middleware(['can:revisar-pacs', 'view:menu.pacs', 'branch.module:pacs'])->prefix('imagenes/revision')->name('imagenes.revision.')->group(function () {
        $pr = \App\Http\Controllers\PacsReviewController::class;
        Route::get('/', [$pr, 'index'])->name('index')->middleware('view:menu.pacs');
        Route::get('/folio/{study}', [$pr, 'lookup'])->name('folio');
        Route::post('/{pacsStudy}/confirmar', [$pr, 'confirm'])->name('confirmar');
        Route::post('/{pacsStudy}/reasignar', [$pr, 'reassign'])->name('reasignar');
        Route::post('/{pacsStudy}/descartar', [$pr, 'discard'])->name('descartar');
        Route::post('/{pacsStudy}/reabrir', [$pr, 'reopen'])->name('reabrir');
    });
    // Medios (cédula 5, 6 y 47-53): discos DICOM, carga de estudios previos desde CD/DVD y objetos no DICOM al
    // PACS. Gates existentes: ver-imagenes (discos, objetos) y revisar-pacs + ver-pacientes (importar).
    Route::prefix('medios')->name('medios.')->group(function () {
        $md = \App\Http\Controllers\Media\DiscJobController::class;
        Route::middleware('can:ver-imagenes')->group(function () use ($md) {
            Route::get('/discos', [$md, 'index'])->name('discos.index');
            Route::post('/discos', [$md, 'store'])->middleware('throttle:30,1,discos-store')->name('discos.store');
            Route::get('/discos/{discJob}', [$md, 'show'])->whereNumber('discJob')->name('discos.show');
            Route::get('/discos/{discJob}/iso', [$md, 'download'])->whereNumber('discJob')->name('discos.iso');
            Route::post('/discos/{discJob}/reintentar', [$md, 'retry'])->whereNumber('discJob')->name('discos.retry');
        });
        $mi = \App\Http\Controllers\Media\MediaImportController::class;
        Route::middleware(['can:revisar-pacs', 'can:ver-pacientes'])->prefix('importar')->name('importar.')->group(function () use ($mi) {
            Route::get('/', [$mi, 'index'])->name('index');
            Route::post('/', [$mi, 'store'])->middleware('throttle:30,1,media-import-store')->name('store');
            Route::post('/{mediaImport}/parte', [$mi, 'chunk'])->whereNumber('mediaImport')->middleware('throttle:3000,1,media-import-chunk')->name('chunk');
            Route::post('/{mediaImport}/analizar', [$mi, 'analyze'])->whereNumber('mediaImport')->name('analyze');
            Route::post('/{mediaImport}/enviar', [$mi, 'send'])->whereNumber('mediaImport')->name('send');
            Route::delete('/{mediaImport}', [$mi, 'discard'])->whereNumber('mediaImport')->name('discard');
        });
        $mn = \App\Http\Controllers\Media\NonDicomController::class;
        Route::middleware(['can:ver-imagenes', 'throttle:60,1,imagenes-no-dicom'])->group(function () use ($mn) {
            Route::post('/adjuntos/{clinicalFile}/pacs', [$mn, 'clinicalFile'])->whereNumber('clinicalFile')->name('nodicom.adjunto');
            Route::post('/estudios/{study}/informe-pacs', [$mn, 'report'])->whereNumber('study')->name('nodicom.informe');
            Route::post('/estudios/{study}/objeto', [$mn, 'upload'])->whereNumber('study')->name('nodicom.objeto');
        });
    });
    Route::get('/studies/dicom-image/{studyImage}/{idx}', [\App\Http\Controllers\DicomImageController::class, 'serveImage'])
        ->middleware('can:ver-interpretaciones')->name('studies.dicom-image');
    // Eliminar una carga DICOM / enlace PACS — solo admin
    Route::delete('/studies/{study}/dicom/{studyImage}', [\App\Http\Controllers\DicomImageController::class, 'destroy'])
        ->middleware('can:es-admin')->name('studies.dicom.destroy');

    // Apoyo IA radiológico (MedGemma) — asíncrono y persistido:
    // warmup (despierta el endpoint) → start (encola) → run (ejecuta y guarda) → list (poll de estado).
    Route::post('/interpretations/ai-warmup', [\App\Http\Controllers\InterpretationAiController::class, 'warmUp'])
        ->middleware('can:apoyo-radiologia')->middleware('radiologia')->name('interpretations.ai-warmup');
    Route::post('/interpretations/{study}/ai-assist', [\App\Http\Controllers\InterpretationAiController::class, 'aiAssist'])
        ->middleware(['can:apoyo-radiologia', 'ai.balance'])->middleware('radiologia')->name('interpretations.ai-assist');
    Route::post('/interpretations/{study}/ai-assist/{analysis}/run', [\App\Http\Controllers\InterpretationAiController::class, 'runAiAssist'])
        ->middleware('can:apoyo-radiologia')->middleware('radiologia')->name('interpretations.ai-assist.run');
    Route::get('/interpretations/{study}/ai-analyses', [\App\Http\Controllers\InterpretationAiController::class, 'aiAnalyses'])
        ->middleware('can:ver-interpretaciones')->middleware('radiologia')->name('interpretations.ai-analyses');

    // Documentación clínica del procedimiento (anestesia, checklist, consentimientos, enfermería)
    Route::middleware('can:ver-interpretaciones')->group(function () {
        // Anestesia, cirugía segura, enfermería y nota quirúrgica: expediente quirúrgico (flag propio,
        // apagado en el demo RIS-PACS). Consentimientos, insumos y diagnósticos siguen disponibles.
        Route::put('/studies/{id}/anesthesia', [\App\Http\Controllers\ProcedureClinicalController::class, 'upsertAnesthesia'])->middleware(['feature.expediente_qx', 'can:editar'])->name('procedures.anesthesia');
        Route::put('/studies/{id}/checklist', [\App\Http\Controllers\ProcedureClinicalController::class, 'upsertChecklist'])->middleware(['feature.expediente_qx', 'can:editar'])->name('procedures.checklist');
        Route::post('/studies/{id}/consents', [\App\Http\Controllers\ProcedureClinicalController::class, 'storeConsent'])->name('procedures.consents.store');
        Route::post('/consents/{id}/sign', [\App\Http\Controllers\ProcedureClinicalController::class, 'signConsent'])->name('procedures.consents.sign');
        Route::post('/studies/{id}/nursing', [\App\Http\Controllers\ProcedureClinicalController::class, 'storeNursing'])->middleware('feature.expediente_qx')->name('procedures.nursing');
        Route::put('/studies/{id}/materials', [\App\Http\Controllers\ProcedureClinicalController::class, 'syncMaterials'])->middleware('can:editar')->name('procedures.materials');
        Route::put('/studies/{id}/surgical-note', [\App\Http\Controllers\ProcedureClinicalController::class, 'upsertSurgicalNote'])->middleware(['feature.expediente_qx', 'can:escribir-nota-clinica'])->name('procedures.surgical-note');
        // Diagnósticos CIE + cama del paciente
        Route::post('/studies/{id}/diagnoses', [\App\Http\Controllers\ProcedureClinicalController::class, 'storeDiagnosis'])->name('procedures.diagnoses.store');
        Route::delete('/diagnoses/{id}', [\App\Http\Controllers\ProcedureClinicalController::class, 'destroyDiagnosis'])->middleware('can:eliminar')->name('procedures.diagnoses.destroy');
        Route::post('/studies/{id}/bed', [\App\Http\Controllers\ProcedureClinicalController::class, 'assignBed'])->middleware('feature.quirofano')->name('procedures.bed.assign');
        Route::delete('/studies/{id}/bed', [\App\Http\Controllers\ProcedureClinicalController::class, 'releaseBed'])->middleware('feature.quirofano')->name('procedures.bed.release');
        // Expediente Quirúrgico (flag propio): notas NOM-004 por estudio + recetas médicas.
        Route::post('/studies/{id}/clinical-note', [\App\Http\Controllers\ProcedureClinicalController::class, 'storeClinicalNote'])->middleware(['feature.expediente_qx', 'can:escribir-nota-clinica'])->name('procedures.clinical-note');
        Route::put('/studies/{id}/prescription', [\App\Http\Controllers\ProcedureClinicalController::class, 'upsertPrescription'])->middleware(['feature.expediente_qx', 'can:escribir-nota-clinica'])->name('procedures.prescription');
        // Kárdex de Enfermería (MAR)
        Route::middleware('feature.expediente_qx')->group(function () {
            Route::put('/studies/{id}/kardex', [\App\Http\Controllers\ProcedureClinicalController::class, 'saveKardex'])->name('procedures.kardex.save');
            Route::post('/studies/{id}/kardex/med', [\App\Http\Controllers\ProcedureClinicalController::class, 'addKardexMed'])->name('procedures.kardex.med');
            Route::post('/kardex-meds/{id}/toggle', [\App\Http\Controllers\ProcedureClinicalController::class, 'toggleKardexMed'])->name('procedures.kardex.toggle');
            Route::delete('/kardex-meds/{id}', [\App\Http\Controllers\ProcedureClinicalController::class, 'destroyKardexMed'])->name('procedures.kardex.destroy');
        });
        Route::get('/cie/search', [\App\Http\Controllers\WardController::class, 'searchCie'])->name('cie.search');
    });

    // Catalogs (Services, Payers, Users) — C-2: solo gestión administrativa
    Route::middleware('can:gestionar-catalogos')->group(function () {
        Route::get('/catalogs', [\App\Http\Controllers\CatalogController::class, 'index'])->name('catalogs.index')->middleware('view:menu.catalogos');
        Route::get('/servicios', [\App\Http\Controllers\CatalogController::class, 'index'])->name('catalogs.services');
        Route::get('/dependencias', [\App\Http\Controllers\CatalogController::class, 'index'])->name('catalogs.payers');
        Route::get('/u', [\App\Http\Controllers\CatalogController::class, 'index'])->name('catalogs.users');
        Route::get('/estudios/categorias', [\App\Http\Controllers\CatalogController::class, 'index'])->name('catalogs.services.legacy');
        Route::post('/catalogs/services', [\App\Http\Controllers\CatalogController::class, 'storeService'])->name('catalogs.services.store');
        Route::post('/catalogs/payers', [\App\Http\Controllers\CatalogController::class, 'storePayer'])->name('catalogs.payers.store');
        Route::post('/catalogs/equipment', [\App\Http\Controllers\CatalogController::class, 'storeEquipment'])->name('catalogs.equipment.store');
        // Unidades: deciden alcance, módulos y ligado PACS de cada sede → solo Admin.
        Route::post('/catalogs/branches', [\App\Http\Controllers\CatalogController::class, 'storeBranch'])->middleware('can:es-admin')->name('catalogs.branches.store');
        Route::post('/catalogs/users', [\App\Http\Controllers\CatalogController::class, 'storeUser'])->name('catalogs.users.store');
        Route::post('/catalogs/users/{id}/pin', [\App\Http\Controllers\CatalogController::class, 'updatePin'])->name('catalogs.users.pin');
        // Catálogo de Quirófanos (recurso AgendaQX) — solo si el módulo de quirófanos está activo.
        Route::post('/catalogs/operating-rooms', [\App\Http\Controllers\CatalogController::class, 'storeOperatingRoom'])
            ->middleware('feature.quirofano')->name('catalogs.operating-rooms.store');
        // Catálogos SEPARADOS de personal quirúrgico (cirujanos/anestesiólogos/enfermeras).
        Route::post('/catalogs/staff', [\App\Http\Controllers\CatalogController::class, 'storeStaff'])
            ->middleware('feature.quirofano')->name('catalogs.staff.store');

        // Configuración DICOM / Modality Worklist (equipos como nodos DICOM + servidor MWL local).
        // Pantalla de infraestructura: Admin + Capturista (NO Administrativo) → can:gestionar-dicom.
        // Además gateada por el feature flag `worklist_enabled` (separación RIS/LIS).
        Route::middleware(['feature.worklist', 'can:gestionar-dicom'])->group(function () {
            Route::get('/dicom', [\App\Http\Controllers\DicomController::class, 'index'])->name('dicom.index')->middleware('view:menu.dicom');
            Route::post('/dicom/equipment', [\App\Http\Controllers\DicomController::class, 'storeEquipment'])->name('dicom.equipment.store')->middleware('cap:menu.dicom,crear');
            Route::put('/dicom/equipment/{equipment}', [\App\Http\Controllers\DicomController::class, 'updateEquipment'])->middleware(['can:editar','cap:menu.dicom,editar'])->name('dicom.equipment.update');
            Route::delete('/dicom/equipment/{equipment}', [\App\Http\Controllers\DicomController::class, 'destroyEquipment'])->middleware('can:eliminar')->name('dicom.equipment.destroy');
            Route::put('/dicom/branch/{branch}', [\App\Http\Controllers\DicomController::class, 'updateBranch'])->middleware(['can:editar','cap:menu.dicom,editar'])->name('dicom.branch.update');
            // Tab "Conexión PACS": guarda config del agente Orthanc + notas/planes de integración.
            Route::post('/dicom/pacs', [\App\Http\Controllers\DicomController::class, 'savePacs'])->middleware('can:editar')->name('dicom.pacs.save');
        });
    });

    // Interfaz HL7 v2.x (docs/HL7.md): orígenes, destinos, equivalencias y bitácora de mensajes.
    // Infraestructura como DICOM: mismo permiso (gestionar-dicom) y su propia vista de menú.
    Route::middleware(['can:gestionar-dicom', 'view:menu.hl7'])->prefix('integraciones/hl7')->name('hl7.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Hl7AdminController::class, 'index'])->name('index');
        Route::post('/sistemas', [\App\Http\Controllers\Hl7AdminController::class, 'storeEndpoint'])->name('endpoints.store');
        Route::put('/sistemas/{endpoint}', [\App\Http\Controllers\Hl7AdminController::class, 'updateEndpoint'])->middleware('can:editar')->name('endpoints.update');
        Route::post('/codigos', [\App\Http\Controllers\Hl7AdminController::class, 'storeCode'])->name('codes.store');
        Route::delete('/codigos/{code}', [\App\Http\Controllers\Hl7AdminController::class, 'destroyCode'])->middleware('can:eliminar')->name('codes.destroy');
        Route::post('/mensajes/{message}/reenviar', [\App\Http\Controllers\Hl7AdminController::class, 'resend'])->name('messages.resend');
    });

    // Finances — C-2: solo gestión administrativa
    Route::middleware(['can:ver-finanzas', 'branch.module:caja'])->group(function () {
        Route::get('/finances', [\App\Http\Controllers\FinanceController::class, 'index'])->name('finances.index')->middleware('view:menu.finanzas');
        Route::get('/finanzas', [\App\Http\Controllers\FinanceController::class, 'index'])->name('finances.legacy');
        Route::get('/finanzas/control', [\App\Http\Controllers\FinanceController::class, 'index'])->name('finances.control.legacy');
        Route::get('/finanzas/cheques', [\App\Http\Controllers\FinanceController::class, 'index'])->name('finances.cheques.legacy');
        Route::get('/finanzas/cuentas', [\App\Http\Controllers\FinanceController::class, 'index'])->name('finances.cuentas.legacy');
        Route::post('/finances/accounts', [\App\Http\Controllers\FinanceController::class, 'storeBankAccount'])->name('finances.accounts.store');
        Route::post('/finances/entries', [\App\Http\Controllers\FinanceController::class, 'storeEntry'])->name('finances.entries.store');
    });

    // Corte de caja por cajero (cada quien imprime el suyo; admin/recepción ven todos + maestro).
    Route::middleware(['can:ver-corte', 'branch.module:caja'])->group(function () {
        Route::get('/corte', [\App\Http\Controllers\CorteController::class, 'index'])->name('corte.index')->middleware('view:menu.corte');
    });

    // ── Caja (feat/caja): cierre y exportación del corte, corrección de cobros, formas de pago
    // y adjuntos de la solicitud. Bloque propio para que el merge con otros frentes sea limpio.
    Route::middleware(['can:ver-corte', 'branch.module:caja'])->group(function () {
        Route::post('/corte/cerrar', [\App\Http\Controllers\CorteController::class, 'close'])->name('corte.close');
        Route::post('/corte/reabrir', [\App\Http\Controllers\CorteController::class, 'reopen'])
            ->middleware('can:supervisar-caja')->name('corte.reopen');
        Route::get('/corte/export', [\App\Http\Controllers\CorteController::class, 'export'])->name('corte.export');
        Route::get('/corte/hoja', [\App\Http\Controllers\CorteController::class, 'sheet'])->name('corte.sheet');
    });
    // Corrección de un cobro (folio, intención, formas, qué ampara) con bitácora; quién puede, en
    // PaymentChangeService (corte cerrado = solo Admin).
    Route::patch('/payments/{payment}', [PaymentController::class, 'update'])->middleware(['can:cobrar', 'branch.module:caja'])->name('payments.update');
    // Cancelar un cobro (P1 de caja): motivo + autorización de supervisión; no se borra nada.
    Route::post('/payments/{payment}/cancelar', [PaymentController::class, 'cancel'])->middleware(['can:cobrar', 'branch.module:caja'])->name('payments.cancel');
    // Catálogo de formas de pago: solo renombrar u ocultar (no hay ruta de borrado a propósito).
    Route::put('/catalogs/payment-methods/{method}', [\App\Http\Controllers\PaymentMethodSettingController::class, 'update'])
        ->middleware(['can:gestionar-catalogos', 'can:editar'])->name('catalogs.payment-methods.update');
    // Adjuntos de la ORDEN DE SOLICITUD (tab Solicitud de la Lista de Trabajo): quedan en el
    // expediente (clinical_files, kind solicitud). Baja solo con `can:eliminar`; la bitácora queda.
    Route::middleware('can:ver-worklist')->group(function () {
        Route::post('/studies/{study}/request-files', [\App\Http\Controllers\StudyRequestFileController::class, 'store'])
            ->middleware(['can:operar-worklist', 'cap:menu.worklist,crear'])->name('studies.request-files.store');
        Route::get('/request-files/{clinicalFile}', [\App\Http\Controllers\StudyRequestFileController::class, 'download'])
            ->name('studies.request-files.download');
        Route::delete('/request-files/{clinicalFile}', [\App\Http\Controllers\StudyRequestFileController::class, 'destroy'])
            ->middleware('can:eliminar')->name('studies.request-files.destroy');
    });

    // ── Flujo RIS de la cédula (licitacion/ris-flujo): panel «Sala» de la lista de trabajo (etapas, notas,
    // protocolo, banderas), impresos de admisión, preferencias de lista y agenda por disponibilidad.
    // Bloque propio para que la integración con otros frentes sea limpia.
    Route::middleware(['can:ver-worklist', 'branch.module:worklist'])->group(function () {
        $wf = \App\Http\Controllers\StudyWorkflowController::class;
        Route::get('/studies/{study}/flujo', [$wf, 'show'])->whereNumber('study')->name('studies.flow');
        Route::middleware('can:operar-worklist')->group(function () use ($wf) {
            Route::post('/studies/{study}/flujo/iniciar', [$wf, 'start'])->whereNumber('study')->name('studies.flow.start');
            Route::post('/studies/{study}/flujo/terminar', [$wf, 'complete'])->whereNumber('study')->name('studies.flow.complete');
            Route::post('/studies/{study}/flujo/interrumpir', [$wf, 'discontinue'])->whereNumber('study')->name('studies.flow.discontinue');
            Route::post('/studies/{study}/flujo/diferir', [$wf, 'defer'])->whereNumber('study')->name('studies.flow.defer');
            Route::post('/studies/{study}/flujo/pasos', [$wf, 'checks'])->whereNumber('study')->name('studies.flow.checks');
            Route::post('/studies/{study}/flujo/prioridad', [$wf, 'priority'])->whereNumber('study')->name('studies.flow.priority');
            Route::post('/studies/{study}/flujo/notas', [$wf, 'addNote'])->whereNumber('study')->name('studies.flow.notes');
            Route::post('/studies/{study}/flujo/consentimiento', [$wf, 'signConsent'])->whereNumber('study')->name('studies.flow.consent');
            Route::post('/studies/{study}/flujo/servicios', [$wf, 'addServices'])->whereNumber('study')->name('studies.flow.services');
        });
    });
    // Preferencias de cada quien sobre sus listas (solo las propias).
    $lp = \App\Http\Controllers\ListPreferenceController::class;
    Route::put('/listas/{list}/columnas', [$lp, 'columns'])->name('lists.columns');
    Route::post('/listas/{list}/filtros', [$lp, 'saveFilter'])->name('lists.filters.save');
    Route::delete('/listas/{list}/filtros', [$lp, 'deleteFilter'])->name('lists.filters.delete');
    Route::middleware(['can:ver-worklist', 'can:operar-worklist'])->group(function () {
        $ap = \App\Http\Controllers\AdmissionPrintController::class;
        Route::get('/studies/{study}/etiqueta-admision.pdf', [$ap, 'label'])->whereNumber('study')->name('studies.admission.label');
        Route::get('/studies/{study}/consentimiento/{type}.pdf', [$ap, 'consent'])->whereNumber('study')->name('studies.admission.consent');
    });
    Route::middleware(['can:ver-agenda', 'branch.module:agenda'])->group(function () {
        $pl = \App\Http\Controllers\AgendaPlanningController::class;
        Route::get('/agenda/disponibilidad', [$pl, 'availability'])->name('agenda.availability');
        Route::get('/agenda/siguiente', [$pl, 'next'])->name('agenda.next');
        Route::get('/agenda/diferidas', [$pl, 'deferred'])->name('agenda.deferred');
        Route::post('/agenda/citas-multiples', [$pl, 'storeBatch'])->middleware(['can:operar-agenda', 'cap:menu.agenda,crear'])->name('agenda.batch');
    });
    Route::middleware(['can:gestionar-catalogos', 'view:menu.catalogos'])->group(function () {
        $rc = \App\Http\Controllers\RisCatalogController::class;
        Route::get('/catalogs/ris', [$rc, 'index'])->name('catalogs.ris');
        Route::post('/catalogs/ris/protocolos', [$rc, 'storeProtocol'])->middleware('can:editar')->name('catalogs.ris.protocols.store');
        Route::put('/catalogs/ris/protocolos/{protocol}', [$rc, 'updateProtocol'])->middleware('can:editar')->name('catalogs.ris.protocols.update');
        Route::put('/catalogs/ris/salas/{equipment}', [$rc, 'syncRoom'])->middleware('can:gestionar-dicom')->name('catalogs.ris.rooms');
    });
    // Tarjeta de cliente frecuente (/tarjetas): quien cobra la consulta, imprime y marca impresa;
    // ajustes y reversos solo `ajustar-puntos`. No hay ruta de borrado: los movimientos se reversan.
    Route::middleware(['feature.cliente_frecuente', 'can:cobrar', 'branch.module:caja'])->group(function () {
        Route::get('/tarjetas', [\App\Http\Controllers\LoyaltyCardController::class, 'index'])->name('tarjetas.index')->middleware('view:menu.tarjetas');
        Route::get('/tarjetas/{patient}/imprimir', [\App\Http\Controllers\LoyaltyCardController::class, 'print'])->name('tarjetas.print');
        Route::post('/tarjetas/{patient}/impresa', [\App\Http\Controllers\LoyaltyCardController::class, 'markPrinted'])->name('tarjetas.printed');
        Route::post('/tarjetas/{patient}/ajuste', [\App\Http\Controllers\LoyaltyCardController::class, 'adjust'])
            ->middleware('can:ajustar-puntos')->name('tarjetas.adjust');
        Route::post('/tarjetas/movimientos/{movement}/reverso', [\App\Http\Controllers\LoyaltyCardController::class, 'reverse'])
            ->middleware('can:ajustar-puntos')->name('tarjetas.reverse');
    });

    // Reports (Directivo, Modalidades, Corte de Caja, Sabana) — C-2
    Route::middleware(['can:ver-reportes', 'branch.module:reportes'])->group(function () {
        Route::get('/reports', [\App\Http\Controllers\ReportController::class, 'index'])->name('reports.index')->middleware('view:menu.reportes');
        Route::get('/reporte', [\App\Http\Controllers\ReportController::class, 'index'])->name('reports.legacy');
        Route::get('/reports/export', [\App\Http\Controllers\ReportController::class, 'export'])->name('reports.export');
        Route::get('/reports/convenio/pdf', [\App\Http\Controllers\ReportController::class, 'convenioPdf'])->name('reports.convenio.pdf');
    });

    // Captura asistida por IA: foto de identificación → borrador de datos del paciente. Solo quien puede dar de
    // alta pacientes (Gate `capturar-identificacion`), antes de revisar saldo o llamar al proveedor.
    Route::post('/patients/scan-id', [\App\Http\Controllers\AiCaptureController::class, 'scanPatientId'])
        ->middleware(['can:capturar-identificacion', 'ai.balance'])->name('patients.scan-id');

    // Créditos de IA (panel: saldo, resumen de uso, recarga). Vista → Admin + Capturista
    // (antes la ruta quedaba abierta a cualquier autenticado). Las recargas (dinero) → solo Admin.
    Route::middleware('can:ver-creditos')->group(function () {
        Route::get('/ai-credits', [\App\Http\Controllers\AiCreditController::class, 'index'])->name('ai-credits.index')->middleware('view:menu.creditos');
        Route::get('/creditos-ia', [\App\Http\Controllers\AiCreditController::class, 'index'])->name('ai-credits.legacy');
    });
    Route::post('/ai-credits/recharge', [\App\Http\Controllers\AiCreditController::class, 'rechargeManual'])->middleware('can:es-admin')->name('ai-credits.recharge');
    Route::post('/ai-credits/stripe-intent', [\App\Http\Controllers\AiCreditController::class, 'createStripeIntent'])->middleware('can:es-admin')->name('ai-credits.stripe-intent');

    // Patients & Clinical History — C-2: matriz de pantalla
    Route::middleware('can:ver-pacientes')->group(function () {
        Route::get('/patients', [\App\Http\Controllers\PatientsController::class, 'index'])->name('patients.index')->middleware('view:menu.pacientes');
        Route::get('/pacientes', [\App\Http\Controllers\PatientsController::class, 'index'])->name('patients.legacy');
        // Alta con `crear`; con `id` modifica, y el controlador pide además `editar` en Pacientes.
        Route::post('/patients', [\App\Http\Controllers\PatientsController::class, 'store'])->name('patients.store')->middleware('cap:menu.pacientes,crear');
        Route::get('/patients/history', [\App\Http\Controllers\PatientsController::class, 'history'])->name('patients.history');
        Route::get('/historial', [\App\Http\Controllers\PatientsController::class, 'history'])->name('patients.history.legacy');

        // Validación de CURP contra RENAPO (Verificamex)
        Route::post('/identity/validate-curp', [\App\Http\Controllers\CurpValidationController::class, 'validateCurp'])->name('identity.validate-curp');
        // Aplicar los datos de RENAPO modifica la identidad de un expediente que ya existe: pide la capacidad de
        // editar Pacientes, la misma con la que la pantalla muestra «Editar».
        Route::post('/identity/apply-renapo', [\App\Http\Controllers\CurpValidationController::class, 'applyRenapoData'])->middleware('cap:menu.pacientes,editar')->name('identity.apply-renapo');
        // Portal del paciente: vincular representante/tutor y transición a mayoría de edad.
        // Ligar un expediente a una cuenta del portal: solo Administración (28-nov-2026). Con solo
        // `ver-pacientes`, cualquiera del personal ligaba cualquier expediente a cualquier cuenta por id.
        // Ninguna pantalla lo usa.
        Route::post('/portal-links', [\App\Http\Controllers\PatientAccountController::class, 'linkRepresentative'])->middleware('can:es-admin')->name('portal.link-representative');
        // Revocar las ligas de tutor (mayoría de edad): solo Administración (29-nov-2026); ninguna pantalla lo usa.
        Route::post('/patients/{id}/transition-adult', [\App\Http\Controllers\PatientAccountController::class, 'transitionToAdult'])->middleware('can:es-admin')->name('patients.transition-adult');

    });

    // Expediente clínico (multimodal): resumen, antecedentes, notas, adjuntos. Gate propio (ver-expediente):
    // además de quien ve Pacientes, el médico de la unidad de hemodiálisis (BM-11).
    Route::middleware('can:ver-expediente')->group(function () {
        Route::get('/patients/{id}/expediente', [\App\Http\Controllers\ExpedienteController::class, 'show'])->name('expediente.show');
        Route::post('/patients/{id}/allergies', [\App\Http\Controllers\ExpedienteController::class, 'storeAllergy'])->name('expediente.allergies.store');
        Route::delete('/allergies/{id}', [\App\Http\Controllers\ExpedienteController::class, 'destroyAllergy'])->middleware('can:eliminar')->name('expediente.allergies.destroy');
        Route::post('/patients/{id}/antecedents', [\App\Http\Controllers\ExpedienteController::class, 'storeAntecedent'])->name('expediente.antecedents.store');
        Route::delete('/antecedents/{id}', [\App\Http\Controllers\ExpedienteController::class, 'destroyAntecedent'])->middleware('can:eliminar')->name('expediente.antecedents.destroy');
        Route::post('/patients/{id}/files', [\App\Http\Controllers\ExpedienteController::class, 'storeFile'])->name('expediente.files.store');
        Route::get('/clinical-files/{id}', [\App\Http\Controllers\ExpedienteController::class, 'downloadFile'])->name('expediente.files.download');
    });

    // ── Unificación de expedientes duplicados (feat/pacientes) ─────────────────
    // Aviso de duplicado al registrar: quien da de alta pacientes (Pacientes y Agenda comparten roles).
    Route::post('/patients/duplicates', [\App\Http\Controllers\PatientMergeController::class, 'duplicates'])
        ->middleware('can:ver-pacientes')->name('patients.duplicates');
    // Unificar y revertir: Recepción, Administrativo y Admin (Gate + PatientMergePolicy).
    Route::middleware('can:unificar-pacientes')->group(function () {
        Route::get('/patients/{patient}/merge', [\App\Http\Controllers\PatientMergeController::class, 'candidates'])->name('patients.merge.candidates');
        Route::get('/patients/{patient}/merge/{candidate}/preview', [\App\Http\Controllers\PatientMergeController::class, 'preview'])->name('patients.merge.preview');
        Route::post('/patients/{patient}/merge', [\App\Http\Controllers\PatientMergeController::class, 'store'])->name('patients.merge.store');
        Route::post('/patient-merges/{merge}/revert', [\App\Http\Controllers\PatientMergeController::class, 'revert'])->name('patients.merge.revert');
    });

    // Notas clínicas: solo médicos/admin (NOM-004). FUERA del grupo ver-pacientes:
    // el médico escribe notas quirúrgicas desde Procedimientos aunque no vea Pacientes.
    Route::post('/patients/{id}/notes', [\App\Http\Controllers\ExpedienteController::class, 'storeNote'])->middleware('can:escribir-nota-clinica')->name('expediente.notes.store');
    Route::post('/clinical-notes/{id}/finalize', [\App\Http\Controllers\ExpedienteController::class, 'finalizeNote'])->middleware('can:escribir-nota-clinica')->name('expediente.notes.finalize');

    // Agenda / Scheduling — C-2: matriz de pantalla
    Route::middleware(['can:ver-agenda', 'branch.module:agenda'])->group(function () {
        Route::get('/agenda', [\App\Http\Controllers\AgendaController::class, 'index'])->name('agenda.index')->middleware('view:menu.agenda');
        Route::post('/agenda/appointments', [\App\Http\Controllers\AgendaController::class, 'store'])->name('agenda.store')->middleware(['can:operar-agenda', 'cap:menu.agenda,crear']);
        // PA-03: mover, redimensionar, editar y borrar citas Agendadas (Recepción y Admin, como en el viejo).
        // Borrar = cancelar la cita (no se elimina el registro), por eso pide «editar» y no «eliminar».
        Route::patch('/agenda/appointments/{id}', [\App\Http\Controllers\AgendaController::class, 'update'])->whereNumber('id')->middleware(['can:editar-citas', 'cap:menu.agenda,editar'])->name('agenda.update');
        Route::delete('/agenda/appointments/{id}', [\App\Http\Controllers\AgendaController::class, 'destroy'])->whereNumber('id')->middleware(['can:editar-citas', 'cap:menu.agenda,editar'])->name('agenda.destroy');
        Route::get('/agenda/events', [\App\Http\Controllers\AgendaController::class, 'events'])->name('agenda.events');
        Route::get('/agenda/study-types', [\App\Http\Controllers\AgendaController::class, 'searchStudyTypes'])->name('agenda.studytypes');
        Route::post('/agenda/blocks', [\App\Http\Controllers\AgendaController::class, 'storeBlock'])->middleware('can:operar-agenda')->name('agenda.blocks.store');
        Route::delete('/agenda/blocks/{id}', [\App\Http\Controllers\AgendaController::class, 'destroyBlock'])->middleware(['can:operar-agenda', 'can:eliminar'])->name('agenda.blocks.destroy');

        // Alta rápida de paciente desde la agenda
        Route::post('/patients/quick', [\App\Http\Controllers\PatientsController::class, 'quickStore'])->middleware('can:operar-agenda')->name('patients.quick');
    });

    // AgendaQX — agenda exclusiva de QUIRÓFANOS (módulo quirúrgico). Gateada por el feature flag
    // `quirofano_enabled` + can:ver-agenda-qx (recepción/admin + médicos cirujanos).
    Route::middleware(['feature.quirofano', 'can:ver-agenda-qx'])->group(function () {
        Route::get('/agenda-qx', [\App\Http\Controllers\AgendaQxController::class, 'index'])->name('agendaqx.index')->middleware('view:menu.agenda_qx');
        Route::get('/agenda-qx/events', [\App\Http\Controllers\AgendaQxController::class, 'events'])->name('agendaqx.events');
        Route::get('/agenda-qx/reportes', [\App\Http\Controllers\AgendaQxController::class, 'reports'])->name('agendaqx.reports');
        Route::post('/agenda-qx/surgeries', [\App\Http\Controllers\AgendaQxController::class, 'store'])->name('agendaqx.store')->middleware('cap:menu.agenda_qx,crear');
        Route::post('/agenda-qx/surgeries/{surgery}/confirm', [\App\Http\Controllers\AgendaQxController::class, 'confirm'])->name('agendaqx.confirm');
        Route::post('/agenda-qx/surgeries/{surgery}/times', [\App\Http\Controllers\AgendaQxController::class, 'times'])->name('agendaqx.times');
        Route::post('/agenda-qx/surgeries/{surgery}/status', [\App\Http\Controllers\AgendaQxController::class, 'updateStatus'])->name('agendaqx.status');
    });

    // ── Biopsias (procedimientos intervencionistas guiados por imagen) ──────────────────────────
    // Bandera `biopsias_enabled` (por defecto encendida; apagada → 404) + Gate `ver-biopsias`.
    // El radiólogo realiza y firma (`realizar-biopsia`); recepción agenda, envía a patología y
    // registra resultado/notificación (`registrar-envio-patologia`). {study} = id del estudio.
    Route::middleware(['feature.biopsias', 'can:ver-biopsias', 'branch.module:biopsias'])->prefix('biopsias')->name('biopsias.')->group(function () {
        Route::get('/', [\App\Http\Controllers\BiopsyController::class, 'index'])->name('index')->middleware('view:menu.biopsias');
        Route::get('/tablero', [\App\Http\Controllers\BiopsyController::class, 'dashboard'])->name('dashboard')->middleware('view:menu.biopsias');
        Route::get('/{study}', [\App\Http\Controllers\BiopsyController::class, 'show'])->whereNumber('study')->name('show')->middleware('view:menu.biopsias');

        Route::middleware('can:realizar-biopsia')->whereNumber('study')->group(function () {
            Route::put('/{study}/preprocedimiento', [\App\Http\Controllers\BiopsyController::class, 'savePreprocedure'])->name('preprocedure');
            Route::put('/{study}/pausa', [\App\Http\Controllers\BiopsyController::class, 'savePause'])->name('pause');
            Route::post('/{study}/muestras', [\App\Http\Controllers\BiopsyController::class, 'storeSpecimen'])->name('specimens.store');
            // Anular una muestra registrada por error (motivo obligatorio; nunca se borra).
            Route::post('/{study}/muestras/{specimen}/anular', [\App\Http\Controllers\BiopsyController::class, 'voidSpecimen'])->whereNumber('specimen')->name('specimens.void');
            Route::put('/{study}/nota', [\App\Http\Controllers\BiopsyController::class, 'saveNote'])->name('note');
            Route::put('/{study}/insumos', [\App\Http\Controllers\BiopsyController::class, 'syncMaterials'])->name('materials');
            Route::post('/{study}/correlacion', [\App\Http\Controllers\BiopsyController::class, 'storeCorrelation'])->name('correlation');
        });

        Route::middleware('can:registrar-envio-patologia')->group(function () {
            Route::post('/{study}/consentimiento', [\App\Http\Controllers\BiopsyController::class, 'storeConsent'])->whereNumber('study')->name('consent.store');
            Route::post('/{study}/consentimiento/{consent}/firmar', [\App\Http\Controllers\BiopsyController::class, 'signConsent'])->whereNumber(['study', 'consent'])->name('consent.sign');
            Route::post('/{study}/envios', [\App\Http\Controllers\BiopsyPathologyController::class, 'storeShipment'])->whereNumber('study')->name('shipments.store');
            Route::post('/envios/{shipment}/recepcion', [\App\Http\Controllers\BiopsyPathologyController::class, 'registerReception'])->whereNumber('shipment')->name('shipments.reception');
            Route::post('/{study}/resultado', [\App\Http\Controllers\BiopsyPathologyController::class, 'storeResult'])->whereNumber('study')->name('result.store');
            Route::post('/{study}/notificacion', [\App\Http\Controllers\BiopsyController::class, 'notifyPatient'])->whereNumber('study')->name('notify');
            Route::post('/{study}/recomendacion', [\App\Http\Controllers\BiopsyController::class, 'completeRecommendation'])->whereNumber('study')->name('recommendation');
        });

        // Impresos con la marca y PDF del laboratorio (cada acceso queda en audit_log).
        Route::get('/{study}/nota.pdf', [\App\Http\Controllers\BiopsyDocumentController::class, 'notePdf'])->whereNumber('study')->name('note.pdf');
        Route::get('/{study}/etiquetas.pdf', [\App\Http\Controllers\BiopsyDocumentController::class, 'labelsPdf'])->whereNumber('study')->name('labels.pdf');
        Route::get('/envios/{shipment}/hoja.pdf', [\App\Http\Controllers\BiopsyDocumentController::class, 'shipmentPdf'])->whereNumber('shipment')->name('shipments.pdf');
        Route::get('/resultados/{result}/archivo', [\App\Http\Controllers\BiopsyPathologyController::class, 'resultFile'])->whereNumber('result')->name('result.file');
    });

    // ── Hemodiálisis (agenda por turnos, sesiones recurrentes y nota de sesión) ───────────────
    // Bandera de INSTANCIA features.hemodialisis (FEATURE_HEMODIALISIS en el .env; apagada → 404) +
    // Gate `ver-hemodialisis`. Agendar: recepción; mover/cancelar además `editar`. Nota: enfermería
    // captura y firma su parte; el médico escribe la suya, cierra y sella.
    Route::middleware(['feature.hemodialisis', 'can:ver-hemodialisis'])->prefix('hemodialisis')->name('hemodialisis.')->group(function () {
        $hd = \App\Http\Controllers\HemodialysisController::class;
        $note = \App\Http\Controllers\HemodialysisNoteController::class;

        Route::get('/', [$hd, 'index'])->name('index')->middleware('view:menu.hemodialisis');

        // Puestos (sillones y máquinas) son catálogo: solo el Administrador los da de alta o modifica
        // (BM-10, decisión de producto, 2026-10-24). Los demás los ven en solo lectura.
        Route::middleware('can:es-admin')->group(function () use ($hd) {
            Route::post('/puestos', [$hd, 'storeStation'])->name('stations.store');
            Route::put('/puestos/{station}', [$hd, 'updateStation'])->whereNumber('station')->name('stations.update');
        });

        Route::middleware('can:agendar-hemodialisis')->group(function () use ($hd) {
            Route::post('/esquemas', [$hd, 'storeSchedule'])->name('schedules.store');
            Route::post('/sesiones', [$hd, 'storeSession'])->name('sessions.store');
            Route::middleware('can:editar')->group(function () use ($hd) {
                Route::post('/esquemas/{schedule}/terminar', [$hd, 'endSchedule'])->whereNumber('schedule')->name('schedules.end');
                Route::put('/sesiones/{session}/mover', [$hd, 'moveSession'])->whereNumber('session')->name('sessions.move');
                Route::post('/sesiones/{session}/cancelar', [$hd, 'cancelSession'])->whereNumber('session')->name('sessions.cancel');
            });
        });

        // Nota de sesión: {study} es el estudio de la sesión (también las importadas, en solo lectura).
        Route::get('/sesion/{study}', [$note, 'show'])->whereNumber('study')->name('note.show');
        Route::get('/sesion/{study}/nota.pdf', [$note, 'pdf'])->whereNumber('study')->name('note.pdf');
        Route::put('/sesion/{study}/nota', [$note, 'save'])->whereNumber('study')->name('note.save');
        Route::post('/sesion/{study}/nota/firma-enfermeria', [$note, 'signNurse'])->whereNumber('study')
            ->middleware('can:firmar-hemodialisis-enfermeria')->name('note.sign-nurse');
        Route::post('/sesion/{study}/nota/firma-medica', [$note, 'signPhysician'])->whereNumber('study')
            ->middleware('can:firmar-hemodialisis-medico')->name('note.sign-physician');
        Route::post('/sesion/{study}/nota/corregir', [$note, 'correct'])->whereNumber('study')->name('note.correct');
    });

    // ── Ilustración para paciente (mastografía) ──────────────────────────────────────────────
    // Pestaña del estudio en Procedimientos. Bandera `ilustracion_mastografia_enabled` (encendida
    // por omisión; apagada → 404) + `radiologia` (404 sin interpretación radiológica) + Gate
    // `ilustrar-mastografia` (403) + vista `proc.ilustracion`.
    // El alcance por estudio (radiólogo asignado, unidad) lo pone StudyIllustrationPolicy. Tabla
    // propia: ni el portal del paciente, ni el PDF del informe, ni las ligas de resultados la tocan.
    // Solo la imagen ROTULADA tiene ruta; la cruda del modelo no tiene ninguna, a propósito.
    Route::middleware(['feature.ilustracion', 'radiologia', 'can:ilustrar-mastografia', 'view:proc.ilustracion'])
        ->name('illustrations.')->group(function () {
            Route::get('/studies/{study}/ilustraciones', [\App\Http\Controllers\StudyIllustrationController::class, 'index'])->whereNumber('study')->name('index');
            Route::get('/studies/{study}/ilustraciones/vista', [\App\Http\Controllers\StudyIllustrationController::class, 'source'])->whereNumber('study')->name('source');
            Route::post('/studies/{study}/ilustraciones/consentimiento', [\App\Http\Controllers\StudyIllustrationController::class, 'prepareConsent'])->whereNumber('study')->name('consent');
            Route::post('/studies/{study}/ilustraciones/consentimiento/{consent}/firmar', [\App\Http\Controllers\StudyIllustrationController::class, 'signConsent'])->whereNumber(['study', 'consent'])->name('consent.sign');
            Route::post('/studies/{study}/ilustraciones', [\App\Http\Controllers\StudyIllustrationController::class, 'store'])->whereNumber('study')->middleware(['ai.balance', 'throttle:20,1,ilustraciones-store'])->name('store');
            Route::post('/studies/{study}/ilustraciones/{studyIllustration}/aprobar', [\App\Http\Controllers\StudyIllustrationController::class, 'approve'])->whereNumber(['study', 'studyIllustration'])->name('approve');
            // Descartar es un cambio de estado, no un borrado (POST, no DELETE). Una aprobada no se descarta.
            Route::post('/studies/{study}/ilustraciones/{studyIllustration}/descartar', [\App\Http\Controllers\StudyIllustrationController::class, 'discard'])->whereNumber(['study', 'studyIllustration'])->name('discard');
            Route::get('/ilustraciones/{studyIllustration}/imagen', [\App\Http\Controllers\StudyIllustrationController::class, 'image'])->whereNumber('studyIllustration')->name('image');
        });

    // Autoguardado transversal de formularios (form_drafts)
    Route::get('/drafts/{formKey}', [\App\Http\Controllers\FormDraftController::class, 'show'])->name('drafts.show');
    Route::put('/drafts/{formKey}', [\App\Http\Controllers\FormDraftController::class, 'store'])->name('drafts.store');
    Route::delete('/drafts/{formKey}', [\App\Http\Controllers\FormDraftController::class, 'destroy'])->name('drafts.destroy');

    // Inventory — C-2: admin/administrativo + técnico
    Route::middleware(['can:gestionar-inventario', 'branch.module:inventario'])->group(function () {
        Route::get('/inventory', [\App\Http\Controllers\InventoryController::class, 'index'])->name('inventory.index')->middleware('view:menu.inventarios');
        // CEYE (cargas de esterilización) y camas/carro rojo: módulo hospitalario, gateado por el
        // flag de quirófano (apagado en el demo RIS-PACS; el código se conserva).
        Route::middleware('feature.quirofano')->group(function () {
            Route::post('/ceye/loads', [\App\Http\Controllers\CeyeController::class, 'storeLoad'])->name('ceye.loads.store');
            Route::post('/ceye/loads/{id}/status', [\App\Http\Controllers\CeyeController::class, 'setStatus'])->name('ceye.loads.status');
            Route::post('/ceye/loads/{id}/link-study', [\App\Http\Controllers\CeyeController::class, 'linkStudy'])->name('ceye.loads.link');
            Route::post('/ward/beds', [\App\Http\Controllers\WardController::class, 'storeBed'])->name('ward.beds.store');
            Route::post('/ward/beds/{id}/status', [\App\Http\Controllers\WardController::class, 'setBedStatus'])->name('ward.beds.status');
            Route::post('/ward/crash-carts', [\App\Http\Controllers\WardController::class, 'storeCart'])->name('ward.carts.store');
            Route::post('/ward/crash-carts/{id}/check', [\App\Http\Controllers\WardController::class, 'storeCartCheck'])->name('ward.carts.check');
        });
        Route::post('/inventory/materials', [\App\Http\Controllers\InventoryController::class, 'storeMaterial'])->name('inventory.materials.store')->middleware('cap:menu.inventarios,crear');
        Route::post('/inventory/stock', [\App\Http\Controllers\InventoryController::class, 'addStock'])->name('inventory.stock.add')->middleware('cap:menu.inventarios,crear');
        Route::post('/inventory/transfer', [\App\Http\Controllers\InventoryController::class, 'transfer'])->name('inventory.transfer');
        // Inventario avanzado (flag propio): proveedores, almacenes y órdenes de compra.
        Route::middleware('feature.inventario_avanzado')->group(function () {
            Route::post('/inventory/suppliers', [\App\Http\Controllers\InventoryController::class, 'storeSupplier'])->name('inventory.suppliers.store')->middleware('cap:menu.inventarios,crear');
            Route::post('/inventory/warehouses', [\App\Http\Controllers\InventoryController::class, 'storeWarehouse'])->name('inventory.warehouses.store')->middleware('cap:menu.inventarios,crear');
            Route::post('/inventory/purchase-orders', [\App\Http\Controllers\InventoryController::class, 'storePurchaseOrder'])->name('inventory.po.store')->middleware('cap:menu.inventarios,crear');
            Route::post('/inventory/purchase-orders/{id}/status', [\App\Http\Controllers\InventoryController::class, 'updatePurchaseOrderStatus'])->name('inventory.po.status');
        });
    });

    // Legal Documents — C-2
    Route::middleware('can:gestionar-legales')->group(function () {
        Route::get('/documentoslegales', [\App\Http\Controllers\LegalDocumentController::class, 'index'])->name('legals.index')->middleware('view:menu.legales');
        Route::post('/documentoslegales/{id}', [\App\Http\Controllers\LegalDocumentController::class, 'update'])->middleware(['can:editar','cap:menu.legales,editar'])->name('legals.update');
    });

    // Marketing (Admin Panel) — C-2
    Route::middleware('can:gestionar-marketing')->group(function () {
        Route::get('/marketing', [\App\Http\Controllers\MarketingPageController::class, 'index'])->name('marketing.index')->middleware('view:menu.marketing');
        Route::get('/mk', [\App\Http\Controllers\MarketingPageController::class, 'index'])->name('marketing.legacy');
        Route::post('/marketing', [\App\Http\Controllers\MarketingPageController::class, 'store'])->name('marketing.store')->middleware('cap:menu.marketing,crear');
        Route::post('/marketing/{id}', [\App\Http\Controllers\MarketingPageController::class, 'update'])->middleware('can:editar')->name('marketing.update');
        Route::delete('/marketing/{id}', [\App\Http\Controllers\MarketingPageController::class, 'destroy'])->middleware('can:eliminar')->name('marketing.destroy');
    });

    // Enlace del portal para compartir por WhatsApp desde Procedimientos (JSON). Pide el permiso de esa pantalla,
    // como «Enviar por correo»; el controlador exige además el estudio a cargo (StudyAccess::canAttend).
    Route::post('/studies/{id}/token', [\App\Http\Controllers\ResultPortalController::class, 'generateToken'])
        ->middleware('can:consultar-interpretaciones')->name('studies.token');

    // Enlaces del portal de un estudio: ver estado, reemitir, imprimir ficha con QR y revocar (con bitácora).
    Route::middleware('can:entregar-resultados')->prefix('studies/{study}/enlaces')->whereNumber('study')
        ->name('studies.links.')->group(function () {
            $sl = \App\Http\Controllers\StudyResultLinkController::class;
            Route::get('/', [$sl, 'index'])->name('index');
            Route::post('/', [$sl, 'store'])->name('store');
            Route::post('/ficha', [$sl, 'ficha'])->name('ficha');
            Route::post('/revocar-todos', [$sl, 'revokeAll'])->middleware('can:editar')->name('revoke-all');
            Route::post('/{token}/revocar', [$sl, 'revoke'])->whereNumber('token')->middleware('can:editar')->name('revoke');
        });
});

// Portal público de resultados (resultados.<dominio>) — SIN login por ID + fecha de nacimiento.
// Acceso sin cuenta: token opaco de UN estudio (QR/correo/WhatsApp/ficha del staff o magic-link de
// autoservicio) + 2º factor en cada apertura; la sesión se limita a ese estudio. Semántica completa
// en docs/portal-resultados.md. La solicitud de enlace lleva throttle:3,1 y respuesta neutra
// (anti-enumeración de correos); todo queda en audit_log.
// Todo el portal lleva cabeceras noindex/no-store/no-referrer (PHI, no indexable).
Route::middleware(['portal.secure', 'portal.sesion'])->group(function () {
    $rp = \App\Http\Controllers\ResultPortalController::class;
    Route::get('/resultados', [$rp, 'index'])->name('results.portal');
    Route::post('/resultados/solicitar-enlace', [$rp, 'requestLink'])
        ->middleware('throttle:3,1,results-request-link')->name('results.request-link');
    Route::get('/resultados/ver/{token}', [$rp, 'accessByToken'])->middleware('throttle:30,1,results-token')->name('results.token');
    // 2º factor (fecha de nacimiento) antes de mostrar PHI; 5 fallos bloquean el token.
    Route::get('/resultados/verificar', [$rp, 'verifyForm'])->name('results.verify');
    Route::post('/resultados/verificar', [$rp, 'verify'])
        ->middleware('throttle:10,1,results-verify-submit')->name('results.verify.submit');
    Route::get('/resultados/bloqueado', [$rp, 'locked'])->name('results.locked');
    Route::get('/resultados/dashboard', [$rp, 'dashboard'])->name('results.dashboard');
    Route::get('/resultados/estudio/{study}', [$rp, 'show'])->whereNumber('study')->name('results.study');
    Route::post('/resultados/logout', [$rp, 'logout'])->name('results.logout');
    Route::get('/resultados/pdf/{studyId}', [$rp, 'downloadPdf'])->whereNumber('studyId')->name('results.pdf');
    // «Ver imágenes»: enlace firmado (HMAC, ≤30 min) atado al estudio → /pacs/ver → visor.
    Route::get('/resultados/estudio/{study}/imagenes', [$rp, 'images'])->whereNumber('study')->name('results.images');

    // Validador del enlace firmado del visor (guía del gateway §2.3-2.4); authcheck es para el
    // `auth_request` de nginx si el visor se sirve detrás del gateway.
    Route::get('/pacs/ver', [\App\Http\Controllers\PacsViewerController::class, 'redeem'])
        ->middleware('throttle:60,1,pacs-viewer')->name('pacs.viewer');
    Route::get('/pacs/authcheck', [\App\Http\Controllers\PacsViewerController::class, 'authcheck'])->name('pacs.authcheck');
    // Nodo FHIR: enlace firmado (15 min, un solo uso) que ImagingStudy entrega al consumidor (Exclie EMR)
    // para abrir el visor de ESTE nodo en un estudio. Deja el permiso del visor atado a esta sesión.
    Route::get('/visor/firmado', [\App\Http\Controllers\Fhir\FhirSignedLinkController::class, 'viewer'])
        ->middleware(['fhir.enabled', 'signed:relative', 'throttle:30,1,fhir-viewer'])->name('fhir.viewer');

    // --- Cuenta persistente del paciente (guard 'patient') ---
    $pa = \App\Http\Controllers\PatientAccountController::class;
    Route::get('/portal/login', [$pa, 'showLogin'])->name('portal.login');
    Route::post('/portal/login/code', [$pa, 'sendCode'])->middleware('throttle:5,1,portal-login-code')->name('portal.login.code');
    Route::post('/portal/login/verify', [$pa, 'verifyCode'])->middleware('throttle:10,1,portal-login-verify')->name('portal.login.verify');
    Route::post('/portal/login/password', [$pa, 'loginPassword'])->middleware('throttle:10,1,portal-login-password')->name('portal.login.password');
    // Alta de cuenta: requiere sesión de token vigente (2º factor superado).
    Route::get('/portal/crear-cuenta', [$pa, 'showClaim'])->name('portal.claim.show');
    // «Crear mi cuenta» manda un correo desde el 28-nov-2026: su propio tope, como pedir código.
    Route::post('/portal/crear-cuenta', [$pa, 'claim'])->middleware('throttle:5,1,portal-crear-cuenta')->name('portal.claim');
    // Portal logueado.
    Route::middleware('auth:patient')->group(function () use ($pa) {
        Route::get('/portal', [$pa, 'home'])->name('portal.home');
        Route::post('/portal/canales', [$pa, 'addChannel'])->name('portal.channels.add');
        Route::post('/portal/logout', [$pa, 'logout'])->name('portal.logout');
    });
});

// Webhook de Stripe para recargas de créditos de IA (público; firma verificada en el controlador, CSRF exento).
Route::post('/stripe/webhook', [\App\Http\Controllers\AiCreditController::class, 'stripeWebhook'])->name('stripe.webhook');

// Public Marketing Campaign Views
Route::get('/mk/ver/{slug}', [\App\Http\Controllers\MarketingPageController::class, 'showPublic'])->name('marketing.public');
Route::get('/mk/ver/slug/{slug}', [\App\Http\Controllers\MarketingPageController::class, 'showPublic'])->name('marketing.public.legacy');

// ── Visor DICOM (OHIF) + proxy DICOMweb (puerto del módulo de Exclie) ─────────
// El proxy sirve QIDO/WADO-RS desde el ZIP DICOM guardado (LocalDicomService, PHP puro).
// OHIF (public/ohif/) consume /api/dicomweb con la cookie de sesión (mismo origen). Pasan el personal,
// la cuenta del paciente o el enlace firmado del portal, atado a un estudio (AuthorizeImagingAccess).
Route::middleware(['imaging.access'])
    ->withoutMiddleware([\App\Http\Middleware\HandleInertiaRequests::class])
    ->prefix('api/dicomweb')->group(function () {
        Route::get('launch/{storedFileId}', [\App\Http\Controllers\Api\DicomWebController::class, 'launch']);
        Route::get('studies', [\App\Http\Controllers\Api\DicomWebController::class, 'studies']);
        Route::get('studies/{studyUID}/series', [\App\Http\Controllers\Api\DicomWebController::class, 'series']);
        Route::get('studies/{studyUID}/series/{seriesUID}/instances', [\App\Http\Controllers\Api\DicomWebController::class, 'instances']);
        Route::get('studies/{studyUID}/series/{seriesUID}/instances/{instanceUID}/frames/{frames}', [\App\Http\Controllers\Api\DicomWebController::class, 'retrieveFrames'])
            ->where(['studyUID' => '[0-9.]+', 'seriesUID' => '[0-9.]+', 'instanceUID' => '[0-9.]+', 'frames' => '[0-9,]+']);
        Route::get('studies/{studyUID}/series/{seriesUID}/instances/{instanceUID}/bulk/{path}', [\App\Http\Controllers\Api\DicomWebController::class, 'retrieveBulk'])
            ->where(['studyUID' => '[0-9.]+', 'seriesUID' => '[0-9.]+', 'instanceUID' => '[0-9.]+', 'path' => '[0-9A-Fa-f]{8}(/[0-9]+/[0-9A-Fa-f]{8})*']);
        Route::get('studies/{studyUID}/series/{seriesUID}/instances/{instanceUID}', [\App\Http\Controllers\Api\DicomWebController::class, 'retrieveInstance']);
        Route::get('studies/{studyUID}/metadata', [\App\Http\Controllers\Api\DicomWebController::class, 'studyMetadata']);
        Route::get('studies/{studyUID}/series/{seriesUID}/metadata', [\App\Http\Controllers\Api\DicomWebController::class, 'seriesMetadata']);
    });

// ── Visor: GSPS e imágenes clave (IHE CPI/KIN), previos, informe, original y película ──────────────
// Lo pide la extensión propia del visor (public/ohif/exclie). Solo personal; el controlador aplica
// ver-imagenes y la sede (ImagingScope) por estudio, y el permiso de cada acción. Ver la nota de diseño interna.
Route::middleware(['auth', 'can:ver-imagenes'])
    ->withoutMiddleware([\App\Http\Middleware\HandleInertiaRequests::class])
    ->prefix('api/viewer')->group(function () {
        $vc = \App\Http\Controllers\Api\ViewerObjectsController::class;
        Route::get('objects', [$vc, 'index'])->name('viewer.objects');
        Route::post('presentation-states', [$vc, 'storePresentationState'])->name('viewer.presentation-states');
        Route::post('key-objects', [$vc, 'storeKeyObject'])->name('viewer.key-objects');
        Route::get('original/{study}/{series}/{instance}', [$vc, 'original'])->name('viewer.original')
            ->where(['study' => '[0-9.]+', 'series' => '[0-9.]+', 'instance' => '[0-9.]+']);
        Route::get('priors', [$vc, 'priors'])->name('viewer.priors');
        Route::get('report', [$vc, 'report'])->name('viewer.report');
        Route::post('film', [$vc, 'film'])->name('viewer.film');
        Route::post('secondary-captures', [$vc, 'storeSecondaryCaptures'])->name('viewer.secondary-captures');
    });

// ── Visor, segunda matriz (renglones 19, 28, 29 y 34): ajustes, preferencias por modalidad y línea de tiempo.
// Solo personal con ver-imagenes; cada quien cambia solo lo suyo. El interruptor de compresión, solo admin.
Route::middleware(['auth'])->withoutMiddleware([\App\Http\Middleware\HandleInertiaRequests::class])->group(function () {
    $vp = \App\Http\Controllers\Api\ViewerPreferencesController::class;
    Route::get('api/viewer/settings', [$vp, 'settings'])->name('viewer.settings');
    Route::put('api/viewer/preferences/{scope}', [$vp, 'save'])->name('viewer.preferences.save');
    Route::delete('api/viewer/preferences/{scope}', [$vp, 'forget'])->name('viewer.preferences.forget');
    Route::get('api/viewer/timeline', [$vp, 'timeline'])->name('viewer.timeline');
    // Renglones 11 y 23: miniaturas y datos de las imágenes de un estudio, desde la lista.
    Route::get('imagenes/estudios/{study}/vista-previa', [\App\Http\Controllers\PacsPreviewController::class, 'show'])
        ->whereNumber('study')->middleware(['can:ver-imagenes', 'throttle:240,1,imagenes-vista-previa'])->name('imagenes.vista-previa');
    Route::middleware('can:es-admin')->group(function () use ($vp) {
        Route::get('configuracion/visor', [$vp, 'adminShow'])->name('settings.viewer.show');
        Route::put('configuracion/visor', [$vp, 'adminUpdate'])->name('settings.viewer.update');
    });
});

// SPA de OHIF: los assets estáticos los sirve Apache (public/ohif/*); esta ruta es el
// fallback para las rutas internas del visor (ej. /ohif/viewer).
// Sirve el index.html del SPA para /ohif y cualquier sub-ruta (/ohif/viewer, etc.).
// En prod lo hace Apache; esta ruta es el fallback (y el único handler bajo `artisan serve`).
$ohifSpa = function () {
    $index = public_path('ohif/index.html');
    abort_unless(is_file($index), 404, 'Visor OHIF no instalado.');

    // Aislamiento de origen (COOP/COEP): OHIF necesita SharedArrayBuffer para MPR/volumen y los códecs
    // WASM en hilos. Va en el documento (aquí) y en los estáticos y workers (nginx, docs/PACS_NGINX.md).
    // Se enciende con PACS_VIEWER_ISOLATION=true DESPUÉS de aplicar nginx: un documento aislado cuyos
    // workers llegan sin COEP no los puede cargar.
    $headers = ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-cache, private'];
    // CSP propia del visor (hashes de los scripts en línea de su index.html, WebAssembly y workers).
    if ($csp = \App\Support\ContentSecurityPolicy::headerName()) {
        $headers[$csp] = \App\Support\ContentSecurityPolicy::forOhif((string) file_get_contents($index));
    }
    if (config('services.pacs.viewer_isolation')) {
        $headers += [
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cross-Origin-Embedder-Policy' => 'require-corp',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];
    }

    return response()->file($index, $headers);
};
Route::get('/ohif', $ohifSpa)->middleware('imaging.access');
Route::get('/ohif/{any}', $ohifSpa)->where('any', '.*')->middleware('imaging.access')->name('ohif.viewer');

// Informes de la cédula PACS/RIS (rama licitacion/ris-informes).
require __DIR__.'/informes.php';

// Colaboración en tiempo real sobre un estudio (rama licitacion/colaboracion, docs/COLABORACION.md).
require __DIR__.'/colaboracion.php';

// Segunda matriz RIS/PACS, sección RIS (rama matriz2/ris).
require __DIR__.'/matriz2.php';
