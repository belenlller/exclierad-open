<?php

use App\Http\Controllers\Fhir\FhirController;
use App\Http\Controllers\Fhir\FhirSignedLinkController;
use Illuminate\Support\Facades\Route;

/*
| Nodo FHIR R4 de solo lectura (docs/NODO_FHIR.md). Fuera del grupo `web`: sin sesión,
| sin cookies y sin CSRF. Prefijo /fhir/r4 y middleware fhir.enabled + fhir.headers en bootstrap/app.php.
*/

Route::get('metadata', [FhirController::class, 'metadata'])->name('fhir.metadata');
Route::post('oauth/token', [FhirController::class, 'token'])->name('fhir.token');

// PDF del informe: enlace firmado (relativo) de 15 min que va en DiagnosticReport.presentedForm.url.
Route::get('informes/{study}/pdf', [FhirSignedLinkController::class, 'reportPdf'])
    ->whereNumber('study')->middleware(['signed:relative', 'throttle:60,1,fhir-report-pdf'])->name('fhir.report.pdf');

Route::middleware('fhir.client')->group(function () {
    Route::get('Patient', [FhirController::class, 'patient'])->name('fhir.patient');
    Route::get('{resource}', [FhirController::class, 'forPatient'])
        ->whereIn('resource', \App\Domain\Fhir\FhirNode::PATIENT_RESOURCES)->name('fhir.resource');
    Route::get('dicomweb/{path}', [FhirController::class, 'dicomweb'])->where('path', '.*')->name('fhir.dicomweb');
    Route::get('dicomweb', [FhirController::class, 'dicomweb']);
});

// Cualquier otra ruta del nodo: el mismo 404 en OperationOutcome.
Route::any('{any}', [FhirController::class, 'notFound'])->where('any', '.*');
