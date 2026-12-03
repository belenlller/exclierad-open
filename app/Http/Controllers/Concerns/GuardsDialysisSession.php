<?php

namespace App\Http\Controllers\Concerns;

use App\Models\AuditLog;
use App\Models\Study;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Hemodiálisis: guardas comunes (el estudio es una sesión y está en la unidad del usuario) y
 * bitácora append-only de cada escritura o acceso a PHI del módulo.
 */
trait GuardsDialysisSession
{
    /** El estudio debe ser una sesión de hemodiálisis (agendada aquí o importada) en el alcance del usuario. */
    protected function guardStudy(Request $request, Study $study): void
    {
        abort_unless(Study::whereKey($study->id)->dialysisSessions()->exists(), 404);
        $this->guardBranch($request, $study->branch_id);
    }

    protected function guardBranch(Request $request, mixed $branchId): void
    {
        $scope = $request->user()->scopedBranch();
        abort_if($scope !== null && (int) $branchId !== $scope, 404);
    }

    protected function audit(Request $request, string $action, string $description, ?int $patientId = null, ?int $studyId = null, array $newValues = [], array $oldValues = []): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'patient_id' => $patientId,
            'study_id' => $studyId,
            'description' => $description,
            'old_values' => $oldValues ?: null,
            'new_values' => $newValues ?: null,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
