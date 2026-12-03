<?php

use App\Http\Controllers\Matriz2;
use Illuminate\Support\Facades\Route;

/*
 * Segunda matriz RIS/PACS, sección RIS (rama matriz2/ris). Se carga desde routes/web.php. Cada ruta
 * lleva su permiso; el detalle por renglón está en la nota de diseño interna.
 */
Route::middleware(['auth'])->group(function () {
    // Renglones 5 y 8: sesión única y vencimiento de la contraseña (solo Administrador, en el controlador).
    Route::put('/configuracion/seguridad-acceso', [Matriz2\AccessPolicyController::class, 'update'])->name('settings.access-policy');

    // Renglón 12: aviso de que otra persona tiene abierto el estudio (no bloquea). Permiso: ver el estudio.
    Route::post('/estudios/{study}/presencia', [Matriz2\StudyPresenceController::class, 'heartbeat'])->whereNumber('study')
        ->middleware('throttle:120,1,studies-presence')->name('studies.presence');
    Route::delete('/estudios/{study}/presencia', [Matriz2\StudyPresenceController::class, 'leave'])->whereNumber('study')->name('studies.presence.leave');

    // Renglón 15: acceso temporal a un estudio para otra cuenta (conceder, revocar, ver los míos).
    Route::get('/estudios/{study}/accesos', [Matriz2\StudyAccessGrantController::class, 'index'])->whereNumber('study')->name('studies.access-grants');
    Route::post('/estudios/{study}/accesos', [Matriz2\StudyAccessGrantController::class, 'store'])->whereNumber('study')->name('studies.access-grants.store');
    Route::post('/estudios/{study}/accesos/{grant}/revocar', [Matriz2\StudyAccessGrantController::class, 'revoke'])
        ->whereNumber(['study', 'grant'])->name('studies.access-grants.revoke');
    Route::get('/estudios-compartidos', [Matriz2\StudyAccessGrantController::class, 'mine'])->name('studies.shared-with-me');

    // Renglones 41 y 58: lector de códigos de barras y QR (tipo teclado o cámara) para la lista de trabajo.
    Route::post('/escaneo/resolver', [Matriz2\ScanController::class, 'resolve'])
        ->middleware(['can:ver-worklist', 'throttle:120,1,scan-resolve'])->name('scan.resolve');

    // Renglones 57 y 58: cobertura del paciente (credencial y titular del seguro).
    Route::middleware('can:ver-pacientes')->group(function () {
        Route::get('/pacientes/{patient}/coberturas', [Matriz2\PatientCoverageController::class, 'index'])->whereNumber('patient')->name('patients.coverages');
        Route::post('/pacientes/{patient}/coberturas', [Matriz2\PatientCoverageController::class, 'store'])->whereNumber('patient')
            ->middleware('can:editar')->name('patients.coverages.store');
        Route::delete('/pacientes/{patient}/coberturas/{coverage}', [Matriz2\PatientCoverageController::class, 'destroy'])
            ->whereNumber(['patient', 'coverage'])->middleware('can:editar')->name('patients.coverages.destroy');
    });

    // Renglones 52 y 54: reglas de conflicto, días festivos y bloqueos por modalidad (permiso fino en el controlador).
    Route::middleware(['can:ver-agenda', 'branch.module:agenda'])->prefix('agenda/reglas')->name('agenda.rules.')->group(function () {
        $ar = Matriz2\AgendaRulesController::class;
        Route::get('/', [$ar, 'index'])->name('index');
        Route::post('/conflictos', [$ar, 'storeRule'])->name('store');
        Route::post('/conflictos/{rule}/alternar', [$ar, 'toggleRule'])->whereNumber('rule')->name('toggle');
        Route::post('/festivos', [$ar, 'storeHoliday'])->name('holidays.store');
        Route::delete('/festivos/{holiday}', [$ar, 'destroyHoliday'])->whereNumber('holiday')->name('holidays.destroy');
        Route::post('/bloqueos-modalidad', [$ar, 'storeModalityBlock'])->name('modality-blocks.store');
    });

    // Renglones 47 y 48: adquisición, mediciones de la modalidad y materiales consumidos.
    Route::middleware(['can:ver-worklist'])->group(function () {
        $aq = Matriz2\StudyAcquisitionController::class;
        Route::get('/estudios/{study}/adquisicion', [$aq, 'show'])->whereNumber('study')->name('studies.acquisition');
        Route::put('/estudios/{study}/adquisicion', [$aq, 'update'])->whereNumber('study')->middleware('can:operar-worklist')->name('studies.acquisition.update');
        Route::post('/estudios/{study}/adquisicion/importar', [$aq, 'import'])->whereNumber('study')->middleware('can:operar-worklist')->name('studies.acquisition.import');
    });

    // Renglón 67: copiar permisos de un usuario a otro o a un grupo (solo Administrador, en el controlador).
    Route::post('/configuracion/permisos/copiar', [Matriz2\PermissionCopyController::class, 'copy'])->name('settings.permissions.copy');

    // Renglón 46: configuración del índice de productividad propio (solo lo de quien lo pide).
    Route::put('/inicio/productividad', [Matriz2\ProductivityIndexController::class, 'update'])->name('dashboard.productivity');

    // Renglón 59: códigos de procedimientos CIE-9-MC y CIE-10 (catálogo por archivo, por tipo de estudio y por estudio).
    $pc = Matriz2\ProcedureCodeController::class;
    Route::get('/catalogos/procedimientos-cie', [$pc, 'page'])->name('procedure-codes.page');
    Route::post('/catalogos/procedimientos-cie/importar', [$pc, 'import'])->name('procedure-codes.import');
    Route::put('/catalogos/procedimientos-cie/tipos/{studyType}', [$pc, 'setStudyTypeCodes'])->whereNumber('studyType')->name('procedure-codes.study-type');
    Route::get('/catalogos/procedimientos-cie/buscar', [$pc, 'search'])->middleware('throttle:120,1,procedure-codes-search')->name('procedure-codes.search');
    Route::get('/estudios/{study}/procedimientos-cie', [$pc, 'studyCodes'])->whereNumber('study')->name('studies.procedure-codes');
    Route::post('/estudios/{study}/procedimientos-cie', [$pc, 'addStudyCode'])->whereNumber('study')->name('studies.procedure-codes.store');
    Route::delete('/estudios/{study}/procedimientos-cie/{code}', [$pc, 'removeStudyCode'])->whereNumber(['study', 'code'])->name('studies.procedure-codes.destroy');

    // Renglón 43: ayuda en línea con el manual de usuario del RIS.
    Route::get('/ayuda', [Matriz2\HelpController::class, 'index'])->name('help');
});
