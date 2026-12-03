<?php

namespace App\Providers;

use App\Domain\Pacs\Worklist\WorklistObserver;
use App\Domain\Pacs\Worklist\WorklistPublisher;
use App\Models\DicomWorklistEntry;
use App\Models\Patient;
use App\Models\Study;
use Illuminate\Support\ServiceProvider;

/**
 * Servicios DICOM propios (Modality Worklist y MPPS, docs/DICOM_MWL_MPPS.md): observa estudios y
 * pacientes para mantener la worklist al día. Aparte de AppServiceProvider para no mezclarse con otros
 * módulos.
 */
class DicomServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(WorklistPublisher::class);
    }

    public function boot(): void
    {
        Study::observe(WorklistObserver::class);
        Patient::observe(WorklistObserver::class);

        // Cita borrada: sus entradas se van en cascada; antes se quitan sus archivos de la worklist.
        Study::deleting(function (Study $study) {
            if (! config('dicom.mwl.enabled')) {
                return;
            }
            DicomWorklistEntry::where('study_id', $study->id)->whereNotNull('file_name')->get()
                ->each(function (DicomWorklistEntry $e) {
                    $path = rtrim((string) config('dicom.mwl.dir'), '/').'/'.$e->file_name;
                    if (is_file($path)) {
                        @unlink($path);
                    }
                });
        });
    }
}
