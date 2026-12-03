<?php

namespace App\Domain\Workflow;

use App\Enums\StudyStatus;
use App\Enums\WorkflowStage;
use App\Events\StudyAdmitted;
use App\Events\StudyExamCompleted;
use App\Events\StudyExamStarted;
use App\Models\AuditLog;
use App\Models\ConsentForm;
use App\Models\Study;
use App\Models\StudyNote;
use App\Models\StudyProtocol;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Avance del estudio en la sala (cédula 80, 105 y 108): admitir, iniciar, terminar, interrumpir y diferir.
 * Es la única puerta para esos tiempos: la lista de trabajo, la agenda y, cuando exista, MPPS (`source`
 * = 'mpps') pasan por aquí. Todas las operaciones son idempotentes y dejan bitácora.
 *
 * Reglas del protocolo (StudyProtocol): desde el RIS no se inicia sin el consentimiento firmado que pide el
 * protocolo, y no se termina sin marcar sus pasos. Desde la modalidad (MPPS) no se bloquea, porque la
 * adquisición ya ocurrió; queda en la bitácora que se saltó la regla.
 *
 * Integración ris-flujo: ExamProgress. Al juntar con licitacion/dicom-mwl-mpps, MppsProcessor llama
 * nCreate → start($study, null, 'mpps') (admite si estaba AGENDADO; ya no hace su propio update de estado),
 * COMPLETED → complete($study, null, 'mpps') y DISCONTINUED → discontinue($study, $motivo, null, 'mpps').
 * La MWL no escucha StudyAdmitted: la publica WorklistObserver al guardarse el estudio en EN_PROCESO.
 */
class ExamProgress
{
    /** Estados de llegada pendiente: AGENDADO y EN_ESPERA (este último solo en datos heredados). */
    private const NOT_ARRIVED = [StudyStatus::AGENDADO, StudyStatus::EN_ESPERA];

    /**
     * Llegada del paciente: AGENDADO o EN_ESPERA → EN_PROCESO (registro de recepción) y hora de admisión.
     * Es el único dueño de esa transición; MPPS N-CREATE la alcanza por start().
     */
    public function admit(Study $study, ?User $by = null, string $source = 'ris'): Study
    {
        if ($study->status === StudyStatus::CANCELADO) {
            throw new WorkflowException('El estudio está cancelado.');
        }
        $pending = in_array($study->status, self::NOT_ARRIVED, true);
        if ($study->admitted_at !== null && ! $pending) {
            return $study;
        }

        $study->forceFill([
            'status' => $pending ? StudyStatus::EN_PROCESO : $study->status,
            'admitted_at' => $study->admitted_at ?? Carbon::now(),
            'deferred_at' => null,
            'deferred_reason' => null,
        ])->save();

        $this->audit($study, $by, 'STUDY_ADMITTED', 'Paciente admitido', $source);
        StudyAdmitted::dispatch($study, $source);

        return $study;
    }

    /** El técnico (o la modalidad) empieza la adquisición. */
    public function start(Study $study, ?User $by = null, string $source = 'ris'): Study
    {
        $stage = WorkflowStage::for($study);
        if (in_array($stage, [WorkflowStage::EN_PROCESO, WorkflowStage::TERMINADO], true)) {
            return $study;
        }
        if ($stage === WorkflowStage::CANCELADO) {
            throw new WorkflowException('El estudio está cancelado.');
        }

        return DB::transaction(function () use ($study, $by, $source, $stage) {
            if (in_array($stage, [WorkflowStage::CITADO, WorkflowStage::DIFERIDO], true)) {
                if ($source !== 'mpps') {
                    throw new WorkflowException('Primero se admite al paciente (registro de recepción).');
                }
                $this->admit($study, $by, $source);
            } elseif ($study->status === StudyStatus::EN_ESPERA) {
                // Dato heredado «En espera» que entra a sala: queda admitido y EN_PROCESO.
                $this->admit($study, $by, $source);
            }

            $missing = $this->missingConsents($study);
            if ($missing !== [] && $source !== 'mpps') {
                throw new WorkflowException('Falta el consentimiento firmado: '.implode(', ', $missing).'.');
            }

            $study->forceFill(['exam_started_at' => Carbon::now(), 'exam_completed_at' => null])->save();
            $this->audit($study, $by, 'STUDY_EXAM_STARTED', 'Adquisición iniciada'
                .($missing !== [] ? ' sin consentimiento firmado ('.implode(', ', $missing).')' : ''), $source);
            StudyExamStarted::dispatch($study, $source);

            return $study;
        });
    }

    /**
     * Adquisición completa. `$checks` marca los pasos del protocolo ([protocol_id => [índices]]); se guardan
     * en el estudio y, desde el RIS, tienen que estar todos.
     *
     * @param  array<int|string, list<int>>|null  $checks
     */
    public function complete(Study $study, ?User $by = null, string $source = 'ris', ?array $checks = null): Study
    {
        $stage = WorkflowStage::for($study);
        if ($stage === WorkflowStage::TERMINADO) {
            return $study;
        }
        if ($stage === WorkflowStage::CANCELADO) {
            throw new WorkflowException('El estudio está cancelado.');
        }
        if ($stage !== WorkflowStage::EN_PROCESO && $source !== 'mpps') {
            throw new WorkflowException('El estudio no está en sala: primero se inicia.');
        }

        return DB::transaction(function () use ($study, $by, $source, $checks, $stage) {
            if ($checks !== null) {
                $study->protocol_checks = $this->normalizeChecks($checks);
            }
            $pending = $this->pendingSteps($study);
            if ($pending !== [] && $source !== 'mpps') {
                throw new WorkflowException('Faltan pasos del protocolo: '.implode('; ', $pending).'.');
            }
            if ($stage !== WorkflowStage::EN_PROCESO) {
                // MPPS COMPLETED sin IN PROGRESS previo: se admite y se inicia en el mismo momento.
                if ($stage !== WorkflowStage::ADMITIDO) {
                    $this->admit($study, $by, $source);
                }
                $study->exam_started_at = Carbon::now();
            }

            $study->exam_completed_at = Carbon::now();
            $study->save();
            $this->audit($study, $by, 'STUDY_EXAM_COMPLETED', 'Adquisición terminada'
                .($pending !== [] ? ' con pasos del protocolo sin marcar' : ''), $source);
            StudyExamCompleted::dispatch($study, $source);

            return $study;
        });
    }

    /** Adquisición interrumpida (MPPS DISCONTINUED o el técnico): vuelve a «admitido» con una nota. */
    public function discontinue(Study $study, string $reason, ?User $by = null, string $source = 'ris'): Study
    {
        if (WorkflowStage::for($study) !== WorkflowStage::EN_PROCESO) {
            return $study;
        }

        return DB::transaction(function () use ($study, $reason, $by, $source) {
            $study->forceFill(['exam_started_at' => null])->save();
            StudyNote::create([
                'study_id' => $study->id, 'user_id' => $by?->id, 'stage' => 'ejecucion',
                'body' => 'Adquisición interrumpida: '.trim($reason),
            ]);
            $this->audit($study, $by, 'STUDY_EXAM_DISCONTINUED', 'Adquisición interrumpida: '.trim($reason), $source);

            return $study;
        });
    }

    /** Cita pospuesta sin fecha nueva: deja libre su horario hasta que se reprograme. */
    public function defer(Study $study, string $reason, ?User $by = null): Study
    {
        if ($study->status !== StudyStatus::AGENDADO) {
            throw new WorkflowException('Solo se difiere una cita que no ha llegado (Citado).');
        }

        return DB::transaction(function () use ($study, $reason, $by) {
            $study->forceFill(['deferred_at' => Carbon::now(), 'deferred_reason' => trim($reason)])->save();
            StudyNote::create([
                'study_id' => $study->id, 'user_id' => $by?->id, 'stage' => 'cita',
                'body' => 'Cita diferida: '.trim($reason),
            ]);
            $this->audit($study, $by, 'STUDY_DEFERRED', 'Cita diferida: '.trim($reason), 'ris');

            return $study;
        });
    }

    /** Protocolos activos de los servicios del estudio. */
    public function protocols(Study $study): Collection
    {
        $typeIds = $study->relationLoaded('studyTypes') ? $study->studyTypes->pluck('id') : $study->studyTypes()->pluck('study_types.id');

        return StudyProtocol::whereIn('study_type_id', $typeIds)->where('active', true)->orderBy('id')->get();
    }

    /** @return list<string> tipos de consentimiento que pide el protocolo y no están firmados */
    public function missingConsents(Study $study): array
    {
        $required = $this->protocols($study)->pluck('consent_type')->filter()->unique()->values();
        if ($required->isEmpty()) {
            return [];
        }
        $signed = ConsentForm::where('study_id', $study->id)->whereNotNull('signed_at')->pluck('type')->unique();

        return $required->diff($signed)->map(fn ($t) => ConsentForm::TYPES[$t] ?? $t)->values()->all();
    }

    /** @return list<string> pasos del protocolo sin marcar, como «Protocolo: paso» */
    public function pendingSteps(Study $study): array
    {
        $checks = $this->normalizeChecks((array) ($study->protocol_checks ?? []));
        $pending = [];
        foreach ($this->protocols($study) as $protocol) {
            $done = $checks[(string) $protocol->id] ?? [];
            foreach ($protocol->stepList() as $i => $step) {
                if (! in_array($i, $done, true)) {
                    $pending[] = "{$protocol->name}: {$step}";
                }
            }
        }

        return $pending;
    }

    /** @return array<string, list<int>> */
    private function normalizeChecks(array $checks): array
    {
        $out = [];
        foreach ($checks as $protocolId => $indexes) {
            $out[(string) (int) $protocolId] = array_values(array_unique(array_map('intval', (array) $indexes)));
        }

        return $out;
    }

    private function audit(Study $study, ?User $by, string $action, string $description, string $source): void
    {
        AuditLog::create([
            'user_id' => $by?->id,
            'action' => $action,
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "{$description} (estudio #{$study->id})",
            'new_values' => ['source' => $source, 'stage' => WorkflowStage::for($study)->value],
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);
    }
}
