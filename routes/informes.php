<?php

use App\Http\Controllers\Informes;
use App\Http\Controllers\ReportTemplateController;
use Illuminate\Support\Facades\Route;

/*
 * Informes de la cédula PACS/RIS (rama licitacion/ris-informes): plantillas y frases, códigos,
 * reportes previos, administración de informes, doble lectura, generador de formularios,
 * cuestionarios, reportes personalizados, colaboración y envío al PACS. Se carga desde routes/web.php.
 * Solo usa permisos que ya existían; no define gates nuevos.
 */
Route::middleware(['auth'])->group(function () {
    // Plantillas y frases del médico (117, 124, 125): editar la propia.
    Route::put('/report-templates/{id}', [ReportTemplateController::class, 'update'])
        ->middleware(['can:escribir-interpretacion', 'radiologia'])->name('report-templates.update');
    Route::get('/report-codes/search', [Informes\ReportCodeController::class, 'search'])
        ->middleware('can:ver-interpretaciones')->name('report-codes.search');

    Route::middleware(['can:consultar-interpretaciones', 'branch.module:interpretacion', 'radiologia'])->group(function () {
        // Administración de informes con historial y filtros (121).
        Route::get('/informes', [Informes\ReportAdminController::class, 'index'])->name('informes.index');
        Route::get('/informes/plantillas', [Informes\ReportAdminController::class, 'templates'])->name('informes.plantillas');
        Route::get('/informes/{interpretation}/versiones', [Informes\ReportAdminController::class, 'versions'])->whereNumber('interpretation')->name('informes.versions');
        // Reportes previos en la ventana de interpretación (123).
        Route::get('/studies/{study}/prior-reports', [Informes\PriorReportController::class, 'index'])->whereNumber('study')->name('informes.prior');
        // Notas de colaboración y estado en línea (68).
        Route::get('/studies/{study}/collab-notes', [Informes\CollabController::class, 'index'])->whereNumber('study')->name('informes.notes');
        Route::post('/studies/{study}/collab-notes', [Informes\CollabController::class, 'store'])->whereNumber('study')->middleware('throttle:60,1,informes-notes-store')->name('informes.notes.store');
        Route::get('/informes/feed', [Informes\CollabController::class, 'feed'])->middleware('throttle:120,1,informes-feed')->name('informes.feed');
        // Formularios por estudio: cuestionarios (103, 106) y plantillas estructuradas (120).
        Route::get('/studies/{study}/forms', [Informes\StudyFormController::class, 'index'])->whereNumber('study')->name('informes.forms');
        Route::post('/studies/{study}/forms/{form}', [Informes\StudyFormController::class, 'store'])->whereNumber(['study', 'form'])->name('informes.forms.store');
        Route::post('/studies/{study}/forms/{form}/invite', [Informes\StudyFormController::class, 'invite'])->whereNumber(['study', 'form'])->name('informes.forms.invite');
        Route::get('/form-responses/{response}/sr', [Informes\StudyFormController::class, 'sr'])->whereNumber('response')->name('informes.forms.sr');
        // Doble lectura (127): estado para todos; registrar lectura, quien aprueba interpretaciones.
        Route::get('/studies/{study}/readings/{studyType}', [Informes\ReadingController::class, 'show'])->whereNumber(['study', 'studyType'])->name('informes.readings');
        Route::post('/studies/{study}/readings/{studyType}', [Informes\ReadingController::class, 'store'])->whereNumber(['study', 'studyType'])
            ->middleware('can:aprobar-interpretacion')->name('informes.readings.store');
        // Firma de nivel 1 de quien transcribe sin perfil de firma (119, 126); la regla vive en SigningProfile.
        Route::post('/interpretations/{interpretation}/firmar-transcripcion', [Informes\TranscriptionSignatureController::class, 'store'])
            ->whereNumber('interpretation')->middleware('can:escribir-interpretacion')->name('informes.transcription.sign');
        // Envío del informe al PACS (52): historial; el reenvío manual, quien aprueba.
        Route::get('/interpretations/{interpretation}/pacs-sends', [Informes\PacsSendController::class, 'index'])->whereNumber('interpretation')->name('informes.pacs');
        Route::post('/interpretations/{interpretation}/pacs-sends', [Informes\PacsSendController::class, 'store'])->whereNumber('interpretation')
            ->middleware(['can:aprobar-interpretacion', 'throttle:20,1,informes-pacs-store'])->name('informes.pacs.store');
    });

    // Generador de formularios y doble lectura por servicio (138, 139, 127): quien gestiona catálogos.
    Route::middleware('can:gestionar-catalogos')->group(function () {
        Route::get('/informes/formularios', [Informes\FormBuilderController::class, 'index'])->name('informes.formularios');
        Route::post('/informes/formularios', [Informes\FormBuilderController::class, 'store'])->name('informes.formularios.store');
        Route::put('/informes/formularios/{form}', [Informes\FormBuilderController::class, 'update'])->whereNumber('form')->name('informes.formularios.update');
        Route::post('/informes/vocabularios', [Informes\FormBuilderController::class, 'storeVocabulary'])->name('informes.vocabularios.store');
        Route::post('/informes/doble-lectura', [Informes\DoubleReadingConfigController::class, 'update'])->name('informes.doble-lectura');
    });

    // Creador de reportes personalizados (131): mismo permiso que Reportes.
    Route::middleware(['can:ver-reportes', 'branch.module:reportes'])->group(function () {
        Route::get('/informes/reportes', [Informes\CustomReportController::class, 'index'])->name('informes.reportes');
        Route::post('/informes/reportes/run', [Informes\CustomReportController::class, 'run'])->middleware('throttle:30,1,informes-reportes-run')->name('informes.reportes.run');
        Route::post('/informes/reportes/export', [Informes\CustomReportController::class, 'export'])->middleware('throttle:30,1,informes-reportes-export')->name('informes.reportes.export');
        Route::post('/informes/reportes', [Informes\CustomReportController::class, 'store'])->name('informes.reportes.store');
        Route::delete('/informes/reportes/{report}', [Informes\CustomReportController::class, 'destroy'])->whereNumber('report')->name('informes.reportes.destroy');
    });
});

// Cuestionario del paciente por enlace (103): sin sesión, con token opaco de un uso y throttle.
Route::get('/cuestionario/{token}', [Informes\QuestionnaireController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:30,1,questionnaire-show')->name('questionnaire.show');
Route::post('/cuestionario/{token}', [Informes\QuestionnaireController::class, 'store'])
    ->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:10,1,questionnaire-store')->name('questionnaire.store');

// Segunda matriz RIS/PACS (rama matriz2/informes).
require __DIR__.'/informes_m2.php';
