<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\Study;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * El expediente es uno solo para todas las unidades (D-16). Cuando el personal de una unidad abre a un
 * paciente que solo tiene estudios en OTRA unidad, queda en `audit_log` con una acción de nombre estable
 * (la usará también el enlace con Exclie). Quien ve todas las unidades no genera este registro (su acceso
 * ya queda en la bitácora general).
 */
final class CrossBranchAccess
{
    /** Nombre estable de la acción en audit_log: no cambiarlo (reportes y enlaces lo buscan por nombre). */
    public const ACTION = 'PATIENT_OTHER_BRANCH_VIEW';

    public static function record(Request $request, User $user, int $patientId, string $context): void
    {
        if ($user->branch_id === null || $user->seesAllBranches()) {
            return;
        }
        $branchIds = Study::where('patient_id', $patientId)->distinct()->pluck('branch_id')->map(fn ($id) => (int) $id)->all();
        if ($branchIds === [] || in_array((int) $user->branch_id, $branchIds, true)) {
            return;
        }

        AuditLog::create([
            'user_id' => $user->id,
            'action' => self::ACTION,
            'patient_id' => $patientId,
            'description' => "Paciente #{$patientId} sin estudios en la unidad de quien lo abre ({$context})",
            'new_values' => ['context' => $context, 'user_branch_id' => (int) $user->branch_id, 'patient_branch_ids' => $branchIds],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
