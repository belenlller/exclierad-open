<?php

use App\Http\Controllers\Informes;
use Illuminate\Support\Facades\Route;

/*
 * Informes de la segunda matriz RIS/PACS (rama matriz2/informes). Se carga desde routes/informes.php.
 * Solo usa permisos que ya existían; no define gates nuevos.
 */
Route::middleware(['auth'])->group(function () {
    // Editor profesional del informe (60): imágenes clave del estudio.
    Route::middleware(['can:escribir-interpretacion', 'radiologia'])->group(function () {
        Route::get('/studies/{study}/report-images', [Informes\ReportImageController::class, 'index'])->whereNumber('study')->name('informes.images');
        Route::post('/studies/{study}/report-images', [Informes\ReportImageController::class, 'store'])->whereNumber('study')
            ->middleware('throttle:60,1,informes-images-store')->name('informes.images.store');
        Route::post('/studies/{study}/report-images/from-capture', [Informes\ReportImageController::class, 'fromCapture'])->whereNumber('study')
            ->middleware('throttle:60,1,informes-images-capture')->name('informes.images.capture');
    });
    // Triple firma (60): elaboración (quien escribe) y revisión (quien aprueba interpretaciones); la regla fina, en SigningProfile.
    Route::get('/interpretations/{interpretation}/firmas', [Informes\ReportSignatureController::class, 'show'])
        ->whereNumber('interpretation')->middleware(['can:escribir-interpretacion', 'radiologia'])->name('informes.signatures');
    Route::post('/interpretations/{interpretation}/firmas/elaboracion', [Informes\ReportSignatureController::class, 'store'])
        ->whereNumber('interpretation')->defaults('level', 'elaboracion')
        ->middleware(['can:escribir-interpretacion', 'radiologia', 'throttle:30,1,informes-signatures-elaboration'])->name('informes.signatures.elaboration');
    Route::post('/interpretations/{interpretation}/firmas/revision', [Informes\ReportSignatureController::class, 'store'])
        ->whereNumber('interpretation')->defaults('level', 'revision')
        ->middleware(['can:aprobar-interpretacion', 'radiologia', 'throttle:30,1,informes-signatures-review'])->name('informes.signatures.review');
    Route::post('/informes/firmas-por-servicio', [Informes\ReportSignatureController::class, 'configure'])
        ->middleware('can:gestionar-catalogos')->name('informes.signatures.config');
    // El informe en Word (60): mismas reglas que el PDF.
    Route::get('/interpretations/{interpretation}/docx', [Informes\ReportExportController::class, 'interpretation'])
        ->whereNumber('interpretation')->middleware(['can:consultar-interpretaciones', 'throttle:30,1,informes-docx'])->name('informes.docx');
    Route::get('/studies/{study}/interpretations/docx', [Informes\ReportExportController::class, 'study'])
        ->whereNumber('study')->middleware(['can:consultar-interpretaciones', 'throttle:30,1,informes-docx-study'])->name('informes.docx.study');
    // Formato del informe impreso (69).
    Route::middleware('can:gestionar-catalogos')->group(function () {
        Route::get('/informes/formato', [Informes\ReportFormatController::class, 'edit'])->name('informes.formato');
        Route::put('/informes/formato', [Informes\ReportFormatController::class, 'update'])->name('informes.formato.update');
    });
    // Estudios combinados bajo un mismo informe y su división (14 y 25).
    Route::get('/studies/{study}/report-group', [Informes\ReportGroupController::class, 'show'])->whereNumber('study')
        ->middleware(['can:escribir-interpretacion', 'radiologia'])->name('informes.groups.show');
    Route::middleware(['can:aprobar-interpretacion', 'radiologia', 'throttle:30,1,informes-aprobacion'])->group(function () {
        Route::post('/studies/{study}/report-group', [Informes\ReportGroupController::class, 'store'])->whereNumber('study')->name('informes.groups.store');
        Route::post('/informes/combinaciones/{group}/separar', [Informes\ReportGroupController::class, 'removeMember'])->whereNumber('group')->name('informes.groups.remove');
        Route::post('/informes/combinaciones/{group}/deshacer', [Informes\ReportGroupController::class, 'dissolve'])->whereNumber('group')->name('informes.groups.dissolve');
    });
    // Documentos del paciente y visor (24, 61 y 62).
    Route::middleware(['can:consultar-interpretaciones', 'throttle:120,1,informes-consulta'])->group(function () {
        Route::get('/patients/{patient}/documentos', [Informes\PatientDocumentController::class, 'index'])->whereNumber('patient')->name('informes.documents');
        Route::post('/patients/{patient}/documentos', [Informes\PatientDocumentController::class, 'store'])->whereNumber('patient')
            ->middleware('can:editar')->name('informes.documents.store');
        Route::get('/documentos/{document}', [Informes\PatientDocumentController::class, 'show'])->whereNumber('document')->name('informes.documents.show');
        Route::get('/documentos/{document}/archivo', [Informes\PatientDocumentController::class, 'file'])->whereNumber('document')->name('informes.documents.file');
        Route::get('/documentos/{document}/anexo', [Informes\PatientDocumentController::class, 'attachment'])->whereNumber('document')->name('informes.documents.attachment');
        Route::post('/documentos/{document}/enlace', [Informes\PatientDocumentController::class, 'link'])->whereNumber('document')
            ->middleware('can:escribir-interpretacion')->name('informes.documents.link');
    });
    // Avisos de estatus al médico remitente (33): configuración del administrador.
    Route::middleware('can:es-admin')->group(function () {
        Route::get('/informes/avisos-remitente', [Informes\ReferrerEmailController::class, 'edit'])->name('informes.referrer-emails');
        Route::put('/informes/avisos-remitente', [Informes\ReferrerEmailController::class, 'update'])->name('informes.referrer-emails.update');
    });
    Route::get('/informes/imagenes/{image}', [Informes\ReportImageController::class, 'show'])->whereNumber('image')
        ->middleware(['can:consultar-interpretaciones', 'radiologia'])->name('informes.images.show');
});

// Baja de los avisos de estatus (33): sin sesión, con enlace firmado y confirmación por POST.
Route::get('/avisos-remitente/baja/{doctor}', [Informes\ReferrerEmailController::class, 'unsubscribeForm'])
    ->whereNumber('doctor')->middleware(['signed', 'throttle:20,1,referrer-unsubscribe'])->name('referrer.unsubscribe');
Route::post('/avisos-remitente/baja/{doctor}', [Informes\ReferrerEmailController::class, 'unsubscribe'])
    ->whereNumber('doctor')->middleware(['signed', 'throttle:20,1,referrer-unsubscribe-confirm'])->name('referrer.unsubscribe.confirm');
