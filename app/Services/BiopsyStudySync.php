<?php

namespace App\Services;

use App\Enums\BiopsyStage;
use App\Enums\StudyStatus;
use App\Models\AuditLog;
use App\Models\BiopsyProcedure;
use Illuminate\Support\Facades\Auth;

/**
 * Biopsias: mantiene el estado del ESTUDIO (lo que se ve en la lista de trabajo) alineado con la
 * etapa del caso, solo por las transiciones de StudyStatus. Nunca fuerza un salto que la máquina
 * no permita: si no hay transición, el estado se queda como está.
 *
 *  - Pausa completa, toma de muestra, envío y resultado → EN_PROCESO.
 *    (En patología se queda EN_PROCESO: EN_ESPERA salió del flujo el 2026-06-24 y no hay un
 *    estado de espera vigente; ver el informe de la fase 2.)
 *  - Correlación firmada sobre el resultado vigente → APROBADO = «Para entrega»: recepción lo
 *    entrega desde la lista de trabajo (WorklistController::deliver) y pasa a ENTREGADO.
 */
class BiopsyStudySync
{
    /** Estado del estudio que corresponde a cada etapa (null = la etapa no mueve el estado). */
    public static function targetFor(BiopsyStage $stage): ?StudyStatus
    {
        return match ($stage) {
            BiopsyStage::TOMA, BiopsyStage::POR_ENVIAR, BiopsyStage::EN_PATOLOGIA,
            BiopsyStage::POR_CORRELACIONAR => StudyStatus::EN_PROCESO,
            BiopsyStage::SEGUIMIENTO, BiopsyStage::CERRADA => StudyStatus::APROBADO,
            default => null,
        };
    }

    /** Aplica la transición si la máquina la permite. Devuelve el estado nuevo o null si no cambió. */
    public function sync(BiopsyProcedure $procedure, ?string $ip = null, ?string $userAgent = null): ?StudyStatus
    {
        $procedure->unsetRelation('specimens')->unsetRelation('currentResult')->unsetRelation('currentCorrelation');
        $study = $procedure->study()->first();
        $procedure->setRelation('study', $study);

        $target = self::targetFor($procedure->stage());
        $from = $study->status;
        if (! $target || $from === $target || ! $from?->canTransitionTo($target)) {
            return null;
        }

        $study->update(['status' => $target]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'STUDY_STATUS_SYNC',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Estudio #{$study->id}: {$from->label()} → {$target->label()} (biopsia {$procedure->folio})",
            'old_values' => ['status' => $from->value],
            'new_values' => ['status' => $target->value],
            'ip_address' => $ip,
            'user_agent' => $userAgent,
        ]);

        return $target;
    }
}
