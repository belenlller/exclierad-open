<?php

namespace App\Http\Controllers;

use App\Domain\Workflow\ExamProgress;
use App\Domain\Workflow\WorkflowException;
use App\Enums\StudyStatus;
use App\Enums\WorkflowStage;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\ConsentForm;
use App\Models\Study;
use App\Models\StudyNote;
use App\Models\StudyType;
use App\Support\StudyIndicators;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Panel «Sala» de la lista de trabajo (cédula 80, 98, 105, 108, 110, 116 y 140): etapa del estudio con
 * sus tiempos, notas por etapa, protocolo con consentimiento y pasos, banderas, y las acciones del técnico
 * (iniciar, terminar, interrumpir), de recepción (diferir) y de ambos (prioridad, agregar servicios).
 * Responde JSON: el panel se refresca solo y la lista se recarga aparte.
 */
class StudyWorkflowController extends Controller
{
    public function __construct(private readonly ExamProgress $progress) {}

    /** GET /studies/{study}/flujo */
    public function show(Request $request, Study $study): JsonResponse
    {
        $this->ensureBranch($study->branch_id, 404);

        return response()->json($this->panel($study), 200, ['Cache-Control' => 'no-store']);
    }

    public function start(Request $request, Study $study): JsonResponse
    {
        return $this->run($study, fn () => $this->progress->start($study, $request->user()));
    }

    public function complete(Request $request, Study $study): JsonResponse
    {
        $validated = $request->validate(['checks' => 'nullable|array', 'checks.*' => 'array', 'checks.*.*' => 'integer|min:0']);

        return $this->run($study, fn () => $this->progress->complete($study, $request->user(), 'ris', $validated['checks'] ?? null));
    }

    public function discontinue(Request $request, Study $study): JsonResponse
    {
        $validated = $request->validate(['reason' => 'required|string|max:500']);

        return $this->run($study, fn () => $this->progress->discontinue($study, $validated['reason'], $request->user()));
    }

    public function defer(Request $request, Study $study): JsonResponse
    {
        $validated = $request->validate(['reason' => 'required|string|max:255']);

        return $this->run($study, fn () => $this->progress->defer($study, $validated['reason'], $request->user()));
    }

    /** Marcar los pasos del protocolo sin terminar el estudio (el técnico avanza paso por paso). */
    public function checks(Request $request, Study $study): JsonResponse
    {
        $validated = $request->validate(['checks' => 'present|array', 'checks.*' => 'array', 'checks.*.*' => 'integer|min:0']);

        return $this->run($study, function () use ($study, $validated) {
            $study->forceFill(['protocol_checks' => array_map(fn ($ix) => array_values(array_map('intval', $ix)), $validated['checks'])])->save();
        });
    }

    /** Bandera de prioridad (cédula 140). */
    public function priority(Request $request, Study $study): JsonResponse
    {
        $validated = $request->validate(['priority' => ['required', Rule::in(['normal', 'urgente'])]]);

        return $this->run($study, function () use ($request, $study, $validated) {
            $before = $study->priority;
            $study->forceFill(['priority' => $validated['priority']])->save();
            $this->audit($request, $study, 'STUDY_PRIORITY', "Prioridad: {$before} → {$validated['priority']}");
        });
    }

    /** Nota de una etapa (cédula 101, 102, 104, 105 y 116). */
    public function addNote(Request $request, Study $study): JsonResponse
    {
        $validated = $request->validate([
            'stage' => ['required', Rule::in(array_keys(StudyNote::STAGES))],
            'body' => 'required|string|max:2000',
        ]);

        return $this->run($study, function () use ($request, $study, $validated) {
            StudyNote::create(['study_id' => $study->id, 'user_id' => $request->user()->id, ...$validated]);
            $this->audit($request, $study, 'STUDY_NOTE', 'Nota de '.StudyNote::STAGES[$validated['stage']]);
        });
    }

    /** Consentimiento del protocolo firmado en papel: queda registrado con su texto y la hora. */
    public function signConsent(Request $request, Study $study): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(array_keys(ConsentForm::TYPES))],
            'witness' => 'nullable|string|max:255',
        ]);

        return $this->run($study, function () use ($request, $study, $validated) {
            $protocol = $this->progress->protocols($study)->firstWhere('consent_type', $validated['type']);
            ConsentForm::create([
                'patient_id' => $study->patient_id,
                'study_id' => $study->id,
                'created_by' => $request->user()->id,
                'type' => $validated['type'],
                'content' => $protocol?->consent_text ?: ConsentForm::TYPES[$validated['type']],
                'witness' => $validated['witness'] ?? null,
                'signed_at' => now(),
            ]);
            $this->audit($request, $study, 'CONSENT_SIGNED', 'Consentimiento firmado: '.ConsentForm::TYPES[$validated['type']]);
        });
    }

    /**
     * El técnico agrega procedimientos al estudio en curso (cédula 110). Solo agrega: quitar o cambiar
     * servicios de un estudio registrado sigue siendo del Administrador (gate editar-estudio-registrado).
     * El costo de lo agregado se calcula en el servidor con el convenio del estudio.
     */
    public function addServices(Request $request, Study $study): JsonResponse
    {
        $validated = $request->validate([
            'study_type_ids' => 'required|array|min:1',
            'study_type_ids.*' => 'integer|exists:study_types,id',
        ]);
        $this->ensureBranch($study->branch_id, 404);
        if (in_array(WorkflowStage::for($study), [WorkflowStage::CANCELADO, WorkflowStage::CITADO, WorkflowStage::DIFERIDO], true)
            || ! in_array($study->status, StudyStatus::awaitingReport(), true)) {
            return response()->json(['error' => 'Solo se agregan procedimientos a un estudio admitido que aún no tiene reporte.'], 422);
        }
        $new = collect($validated['study_type_ids'])->map(fn ($v) => (int) $v)->unique()
            ->diff($study->studyTypes()->pluck('study_types.id'))->values()->all();
        if ($new === []) {
            return response()->json(['error' => 'Esos procedimientos ya están en el estudio.'], 422);
        }
        if ($missing = Branch::find($study->branch_id)?->notOffered($new)) {
            return response()->json(['error' => AgendaController::notOfferedMessage($study->branch_id, $missing)], 422);
        }

        DB::transaction(function () use ($request, $study, $new) {
            $study->studyTypes()->attach($new);
            app(\App\Services\StudyCostService::class)->build($study, $new, (int) $study->payer_id);
            $this->audit($request, $study, 'STUDY_SERVICES_ADDED', 'Procedimientos agregados por '.$request->user()->name.': '
                .StudyType::whereKey($new)->orderBy('name')->pluck('name')->implode(', '));
        });

        return response()->json($this->panel($study->fresh()));
    }

    /** @return array<string, mixed> */
    private function panel(Study $study): array
    {
        $study->load(['patient', 'studyTypes:id,name', 'technician:id,name', 'equipment:id,name,code',
            'stageNotes.author:id,name', ...StudyIndicators::EAGER]);
        StudyIndicators::apply(collect([$study]));
        $checks = (array) ($study->protocol_checks ?? []);
        $signed = ConsentForm::where('study_id', $study->id)->whereNotNull('signed_at')->get(['type', 'signed_at', 'witness']);

        return [
            'study_id' => $study->id,
            'stage' => $study->getAttribute('stage'),
            // Estado de la prueba (matriz 2, renglón 44) y pasos que le tocan a quien mira (renglón 40).
            'test_state' => $study->getAttribute('test_state'),
            'test_states' => \App\Enums\TestState::options(),
            'my_steps' => array_map(fn ($s) => $s->value, \App\Enums\TestState::stepsFor(request()->user()?->role)),
            'images' => $study->getAttribute('images_state'),
            'flags' => $study->getAttribute('flags'),
            'priority' => $study->priority,
            'patient_unidentified' => (bool) $study->patient?->is_unidentified,
            'timeline' => array_values(array_filter([
                ['key' => 'citado', 'label' => 'Fecha programada', 'at' => $study->study_date?->toIso8601String()],
                ['key' => 'admitido', 'label' => 'Admisión', 'at' => $study->admitted_at?->toIso8601String()],
                ['key' => 'en_proceso', 'label' => 'Inicio en sala', 'at' => $study->exam_started_at?->toIso8601String()],
                ['key' => 'terminado', 'label' => 'Fin de adquisición', 'at' => $study->exam_completed_at?->toIso8601String()],
                ['key' => 'diferido', 'label' => 'Diferido', 'at' => $study->deferred_at?->toIso8601String(), 'note' => $study->deferred_reason],
                ['key' => 'cancelado', 'label' => 'Cancelado', 'at' => $study->cancelled_at?->toIso8601String(), 'note' => $study->cancel_reason],
            ], fn ($e) => $e['at'] !== null)),
            'notes' => $study->stageNotes->map->toPanel()->values(),
            // La nota única de la cita o del registro (campo `notes`) sigue visible como nota heredada.
            'legacy_note' => $study->notes,
            'protocols' => $this->progress->protocols($study)->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'study_type_id' => $p->study_type_id,
                'preparation' => $p->preparation,
                'technique' => $p->technique,
                'requires_contrast' => $p->requires_contrast,
                'consent_type' => $p->consent_type,
                'consent_label' => $p->consent_type ? (ConsentForm::TYPES[$p->consent_type] ?? $p->consent_type) : null,
                'consent_signed' => $p->consent_type ? $signed->contains('type', $p->consent_type) : null,
                'steps' => $p->stepList(),
                'checked' => array_values(array_map('intval', (array) ($checks[(string) $p->id] ?? []))),
            ])->values(),
            'missing_consents' => $this->progress->missingConsents($study),
            'pending_steps' => $this->progress->pendingSteps($study),
            'can' => [
                'start' => WorkflowStage::for($study) === WorkflowStage::ADMITIDO,
                'complete' => WorkflowStage::for($study) === WorkflowStage::EN_PROCESO,
                'discontinue' => WorkflowStage::for($study) === WorkflowStage::EN_PROCESO,
                'defer' => WorkflowStage::for($study) === WorkflowStage::CITADO,
                'add_services' => in_array(WorkflowStage::for($study), [WorkflowStage::ADMITIDO, WorkflowStage::EN_PROCESO, WorkflowStage::TERMINADO], true)
                    && in_array($study->status, StudyStatus::awaitingReport(), true),
            ],
            'stages' => WorkflowStage::options(),
            'note_stages' => collect(StudyNote::STAGES)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
        ];
    }

    private function run(Study $study, \Closure $action): JsonResponse
    {
        $this->ensureBranch($study->branch_id, 404);
        try {
            $action();
        } catch (WorkflowException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($this->panel($study->fresh()));
    }

    private function audit(Request $request, Study $study, string $action, string $description): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "{$description} (estudio #{$study->id})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
