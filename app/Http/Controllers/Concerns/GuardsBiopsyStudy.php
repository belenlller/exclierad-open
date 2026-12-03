<?php

namespace App\Http\Controllers\Concerns;

use App\Models\AuditLog;
use App\Models\BiopsyProcedure;
use App\Models\Study;
use App\Services\BiopsyStudySync;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Biopsias: guardas comunes de los controladores del módulo (estudio intervencionista dentro del
 * alcance de unidad del usuario) y bitácora append-only de cada escritura o acceso a PHI.
 */
trait GuardsBiopsyStudy
{
    /** El estudio debe ser intervencionista y estar dentro del alcance de unidad del usuario. */
    protected function guardStudy(Request $request, Study $study): void
    {
        abort_unless($study->studyTypes()->where('is_interventional', true)->exists(), 404);

        $branchId = $request->user()->scopedBranch();
        abort_if($branchId !== null && $study->branch_id !== $branchId, 404);
    }

    /** Alinea el estado del estudio con la etapa del caso (solo transiciones de StudyStatus). */
    protected function syncStudyStatus(Request $request, ?BiopsyProcedure $procedure): void
    {
        if ($procedure) {
            app(BiopsyStudySync::class)->sync($procedure, $request->ip(), $request->userAgent());
        }
    }

    protected function audit(Request $request, Study $study, string $action, string $description): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => $description,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
