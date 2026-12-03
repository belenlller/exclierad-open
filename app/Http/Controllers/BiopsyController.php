<?php

namespace App\Http\Controllers;

use App\Enums\BiopsyStage;
use App\Enums\UserRole;
use App\Http\Controllers\Concerns\GuardsBiopsyStudy;
use App\Models\AuditLog;
use App\Models\BiopsyProcedure;
use App\Models\BiopsySpecimen;
use App\Models\ClinicalNote;
use App\Models\ConsentForm;
use App\Models\DocumentSeal;
use App\Models\LegalDocument;
use App\Models\Material;
use App\Models\PathologyLab;
use App\Models\PathologyResult;
use App\Models\RadpathCorrelation;
use App\Models\Study;
use App\Models\StudyMaterialConsumption;
use App\Models\SurgicalChecklist;
use App\Services\BiopsySafetyBoard;
use App\Services\DocumentSealService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Módulo de BIOPSIAS (procedimientos intervencionistas guiados por imagen).
 *
 * Flujo: orden y agenda (Study normal con tipo intervencionista) → preprocedimiento →
 * consentimiento → pausa de seguridad (bloqueante) → muestras rotuladas y nota NOM-004 →
 * envío a patología (BiopsyPathologyController) → resultado → correlación radio-patológica →
 * notificación al paciente y cumplimiento de la recomendación. Tablero de seguridad aparte.
 *
 * Reutiliza lo quirúrgico (sin encenderlo): ConsentForm + LegalDocument, SurgicalChecklist
 * (time_out), el motor de notas por esquema de ProcedureClinicalController y su consumo de
 * insumos por estudio. Toda escritura deja rastro en audit_log.
 */
class BiopsyController extends Controller
{
    use GuardsBiopsyStudy;

    /** Código del documento legal que sirve de plantilla del consentimiento. */
    public const CONSENT_TEMPLATE_CODE = 'consent_biopsy';

    /** Roles de radiólogo a los que aplica «solo mis asignados» (los de InterpretationController::index). */
    private const RADIOLOGIST_ROLES = [UserRole::MEDICO, UserRole::DOCTOR_EXTERNO,
        UserRole::RADIOLOGO_MAESTRO, UserRole::RADIOLOGO_RESIDENTE];

    // ── Lectura ──────────────────────────────────────────────────────────────

    /** Lista de trabajo de biopsias: casos abiertos (o todos) con su etapa y responsable. */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $branchId = $user->scopedBranch($request->input('branch_id'));
        $filter = $request->input('etapa', 'abiertas');
        $search = trim((string) $request->input('q', ''));
        $overdueDays = $this->overdueDays($request);
        // «Solo mis asignados»: el radiólogo sin el permiso scope.todos_estudios ve solo los casos
        // donde es el radiólogo asignado (mismo criterio que InterpretationController::index).
        $onlyMine = in_array($user->role, self::RADIOLOGIST_ROLES, true) && ! $user->seesAllStudies();

        $studies = Study::interventional()
            ->with(['patient', 'branch:id,name', 'studyTypes.modality', 'radiologist:id,name',
                'surgicalChecklist', 'biopsyProcedure.specimens', 'biopsyProcedure.shipments',
                'biopsyProcedure.currentResult', 'biopsyProcedure.currentCorrelation'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($onlyMine, fn ($q) => $q->where('radiologist_id', $user->id))
            ->when($search !== '', fn ($q) => $q->where(function ($w) use ($search) {
                $w->whereHas('patient', fn ($p) => $p->buscar($search))
                    ->orWhereHas('biopsyProcedure', fn ($b) => $b->where('folio', 'like', "%{$search}%"));
            }))
            ->where('study_date', '>=', Carbon::now()->subYear())
            ->orderByDesc('study_date')
            ->get();

        $rows = $studies->map(function (Study $s) use ($overdueDays) {
            // La relación inversa ya está cargada: evita recargar el estudio desde el caso.
            $s->biopsyProcedure?->setRelation('study', $s);
            $stage = BiopsyProcedure::stageForStudy($s);
            $p = $s->biopsyProcedure;
            $type = $s->studyTypes->firstWhere('is_interventional', true) ?? $s->studyTypes->first();

            return [
                'study_id' => $s->id,
                'folio' => $p?->folio,
                'study_date' => $s->study_date?->toIso8601String(),
                'patient' => $s->patient?->full_name,
                'branch' => $s->branch?->name,
                'procedure' => $type?->name,
                'guidance' => BiopsyProcedure::GUIDANCE[BiopsyProcedure::MODALITY_GUIDANCE[$type?->modality?->code] ?? ''] ?? null,
                'target' => $p ? trim((BiopsyProcedure::ORGANS[$p->target_organ] ?? '').' '.($p->laterality ? '· '.BiopsyProcedure::LATERALITIES[$p->laterality] : '')) : null,
                'radiologist' => $s->radiologist?->name,
                'stage' => $this->stagePayload($stage),
                'alerts' => $p ? BiopsySafetyBoard::alertsFor($p, $overdueDays) : [],
            ];
        });

        if ($filter === 'abiertas') {
            $rows = $rows->reject(fn ($r) => in_array($r['stage']['value'], [BiopsyStage::CERRADA->value, BiopsyStage::CANCELADA->value], true));
        } elseif ($filter !== 'todas' && BiopsyStage::tryFrom($filter)) {
            $rows = $rows->where('stage.value', $filter);
        }

        return Inertia::render('Biopsias/Index', [
            'rows' => $rows->values(),
            'filters' => ['etapa' => $filter, 'q' => $search, 'dias' => $overdueDays, 'only_mine' => $onlyMine],
            'stages' => BiopsyStage::options(),
        ]);
    }

    /** Tablero de seguridad (resultados perdidos, discordantes, seguimientos, tiempos). */
    public function dashboard(Request $request, BiopsySafetyBoard $board): Response
    {
        $branchId = $request->user()->scopedBranch($request->input('branch_id'));
        $days = $this->overdueDays($request);

        return Inertia::render('Biopsias/Dashboard', [
            'board' => $board->build($branchId, $days),
            'filters' => ['dias' => $days],
        ]);
    }

    /** Expediente del caso: los 8 pasos en una sola pantalla. */
    public function show(Request $request, Study $study): Response
    {
        $this->guardStudy($request, $study);
        $study->load(['patient.allergies', 'branch:id,name', 'payer:id,name', 'doctor:id,name',
            'radiologist:id,name', 'studyTypes.modality', 'studyTypes.materials:id,name,measure_unit',
            'surgicalChecklist', 'materialConsumptions.material:id,name,measure_unit']);

        $p = $study->biopsyProcedure()->with(['specimens.shipment:id,folio', 'specimens.voider:id,name', 'shipments.lab', 'shipments.specimens:id,pathology_shipment_id,code',
            'results.recorder:id,name', 'results.file:id,title', 'correlations.signer:id,name', 'currentResult', 'currentCorrelation',
            'preprocedureUser:id,name', 'performer:id,name', 'notifier:id,name', 'recommendationDoneBy:id,name'])->first();
        $p?->setRelation('study', $study);
        $stage = $p ? $p->stage() : BiopsyProcedure::stageForStudy($study);
        $correlationSeals = $p ? app(\App\Services\SealVerifier::class)->verifyMany($p->correlations) : [];

        $patient = $study->patient;
        $notes = ClinicalNote::where('study_id', $study->id)->where('type', BiopsyProcedure::NOTE_TYPE)
            ->with(['author:id,name', 'approver:id,name'])->orderByDesc('version')->get();
        $current = $notes->firstWhere('is_current', true);
        $type = $study->studyTypes->firstWhere('is_interventional', true) ?? $study->studyTypes->first();
        $pause = $study->surgicalChecklist?->time_out ?? [];

        return Inertia::render('Biopsias/Show', [
            'study' => [
                'id' => $study->id,
                'date' => $study->study_date?->toIso8601String(),
                'status' => $study->status?->label(),
                'branch' => $study->branch?->name,
                'payer' => $study->payer?->name,
                'doctor' => $study->doctor?->name,
                'radiologist' => $study->radiologist?->name,
                'procedure' => $type?->name,
                'suggested_guidance' => BiopsyProcedure::suggestedGuidance($study),
            ],
            'patient' => [
                'name' => $patient?->full_name,
                'birth_date' => $patient?->birth_date?->format('d/m/Y'),
                'age' => $patient?->age,
                'gender' => $patient?->gender,
                'phone' => $patient?->phone_primary,
                'allergies' => $patient?->allergies->map(fn ($a) => trim($a->substance.($a->reaction ? " ({$a->reaction})" : '')))->values(),
            ],
            'stage' => $this->stagePayload($stage),
            'procedure' => $p ? [
                ...$p->only(['id', 'folio', 'indication', 'target_organ', 'target_site', 'laterality',
                    'prior_classification_system', 'prior_classification', 'anticoagulant_status',
                    'anticoagulant_detail', 'allergies', 'notification_channel', 'recommendation_note']),
                'preprocedure_at' => $p->preprocedure_at?->toIso8601String(),
                'preprocedure_by' => $p->preprocedureUser?->name,
                'performed_at' => $p->performed_at?->toIso8601String(),
                'performed_by' => $p->performer?->name,
                'patient_notified_at' => $p->patient_notified_at?->toIso8601String(),
                'notified_by' => $p->notifier?->name,
                'recommendation_done_at' => $p->recommendation_done_at?->toIso8601String(),
                'recommendation_done_by' => $p->recommendationDoneBy?->name,
                'alerts' => BiopsySafetyBoard::alertsFor($p, $this->overdueDays($request)),
            ] : null,
            'consents' => ConsentForm::where('study_id', $study->id)->where('type', BiopsyProcedure::CONSENT_TYPE)
                ->orderByDesc('id')->get(['id', 'content', 'witness', 'signed_at', 'created_at']),
            'pause' => [
                'complete' => (bool) $study->surgicalChecklist?->isBiopsyPauseComplete(),
                'completed_at' => $study->surgicalChecklist?->isBiopsyPauseComplete() ? $study->surgicalChecklist->completed_at?->toIso8601String() : null,
                'items' => collect(SurgicalChecklist::BIOPSY_TIME_OUT)->map(fn ($label, $key) => [
                    'key' => $key, 'label' => $label,
                    'done' => ! empty($pause[$key]['done']), 'by' => $pause[$key]['by'] ?? null, 'at' => $pause[$key]['at'] ?? null,
                ])->values(),
            ],
            'note' => $current ? [
                'id' => $current->id,
                'version' => $current->version,
                'structured' => $current->structured ?? [],
                'content' => $current->content,
                'finalized_at' => $current->finalized_at?->toIso8601String(),
                'approved_by' => $current->approver?->name,
                'author' => $current->author?->name,
                'seal_hash' => $current->finalized_at ? DocumentSeal::where('sealable_type', ClinicalNote::class)
                    ->where('sealable_id', $current->id)->latest('id')->value('seal_hash') : null,
                // Estado del sello (íntegro, reasignado por unificación de expedientes o alterado).
                'seal' => $current->finalized_at ? app(\App\Services\SealVerifier::class)->verifyDocument($current) : null,
            ] : null,
            'noteHistory' => $notes->reject(fn ($n) => $n->id === $current?->id)->map(fn ($n) => [
                'id' => $n->id, 'version' => $n->version, 'content' => $n->content,
                'finalized_at' => $n->finalized_at?->toIso8601String(), 'approved_by' => $n->approver?->name,
            ])->values(),
            'specimens' => $p ? $p->specimens->map(fn (BiopsySpecimen $s) => [
                ...$s->only(['id', 'sequence', 'code', 'fixative', 'site', 'laterality', 'cores', 'description']),
                'collected_at' => $s->collected_at?->toIso8601String(),
                'shipment' => $s->shipment?->folio,
                'voidable' => ! $s->voided_at && ! $s->hasCurrentResult($p->currentResult),
                'voided_at' => $s->voided_at?->toIso8601String(),
                'voided_by' => $s->voider?->name,
                'void_reason' => $s->void_reason,
            ])->values() : [],
            'shipments' => $p ? $p->shipments->map(fn ($sh) => [
                'id' => $sh->id, 'folio' => $sh->folio, 'lab' => $sh->lab?->name, 'courier' => $sh->courier, 'notes' => $sh->notes,
                'sent_at' => $sh->sent_at?->toIso8601String(), 'received_at' => $sh->received_at?->toIso8601String(),
                'received_by_name' => $sh->received_by_name, 'specimens' => $sh->specimens->pluck('code'),
            ])->values() : [],
            'results' => $p ? $p->results->map(fn (PathologyResult $r) => [
                ...$r->only(['id', 'diagnosis', 'category', 'pathologist_name', 'lab_report_number', 'version']),
                'is_current' => (bool) $r->is_current,
                'reported_on' => $r->reported_on?->toDateString(),
                'received_at' => $r->received_at?->toIso8601String(),
                'recorded_by' => $r->recorder?->name,
                'has_file' => $r->clinical_file_id !== null,
            ])->values() : [],
            'correlations' => $p ? $p->correlations->map(fn (RadpathCorrelation $c) => [
                ...$c->only(['id', 'pathology_result_id', 'concordance', 'final_category', 'recommendation', 'rationale', 'version']),
                'is_current' => (bool) $c->is_current,
                'follow_up_due_on' => $c->follow_up_due_on?->toDateString(),
                'signed_at' => $c->signed_at?->toIso8601String(),
                'signed_by' => $c->signer?->name,
                'on_current_result' => $c->pathology_result_id === $p->currentResult?->id,
                // Estado del sello (íntegro o alterado), igual que la nota.
                'seal' => $correlationSeals[$c->id] ?? null,
            ])->values() : [],
            'materials' => [
                'consumed' => $study->materialConsumptions->map(fn ($m) => [
                    'material_id' => $m->material_id, 'name' => $m->material?->name,
                    'unit' => $m->material?->measure_unit, 'quantity' => (float) $m->quantity,
                ])->values(),
                // BOM de los tipos del estudio: receta sugerida si aún no hay consumo capturado.
                'bom' => $study->studyTypes->flatMap(fn ($t) => $t->materials)->map(fn ($m) => [
                    'material_id' => $m->id, 'name' => $m->name, 'unit' => $m->measure_unit, 'quantity' => (float) $m->pivot->quantity,
                ])->unique('material_id')->values(),
                'catalog' => Material::where('active', true)->orderBy('name')->get(['id', 'name', 'measure_unit']),
            ],
            'catalogs' => [
                'organs' => BiopsyProcedure::ORGANS,
                'lateralities' => BiopsyProcedure::LATERALITIES,
                'classifications' => BiopsyProcedure::CLASSIFICATIONS,
                'anticoagulant' => BiopsyProcedure::ANTICOAGULANT_STATUS,
                'guidance' => BiopsyProcedure::GUIDANCE,
                'fixatives' => BiopsySpecimen::FIXATIVES,
                'labs' => PathologyLab::active()->orderBy('name')->get(['id', 'name', 'turnaround_days']),
                'result_categories' => PathologyResult::CATEGORIES,
                'result_tones' => PathologyResult::CATEGORY_TONES,
                'concordance' => RadpathCorrelation::CONCORDANCE,
                'recommendations' => RadpathCorrelation::RECOMMENDATIONS,
                'needs_action' => RadpathCorrelation::NEEDS_ACTION,
                'action_recommendations' => RadpathCorrelation::ACTION_RECOMMENDATIONS,
                'channels' => BiopsyProcedure::NOTIFICATION_CHANNELS,
                'note_schema' => ProcedureClinicalController::NOTE_SCHEMAS[BiopsyProcedure::NOTE_TYPE],
            ],
            'permissions' => [
                'realizar' => Gate::allows('realizar-biopsia'),
                'registrar' => Gate::allows('registrar-envio-patologia'),
            ],
        ]);
    }

    // ── 2. Preprocedimiento y consentimiento ─────────────────────────────────

    public function savePreprocedure(Request $request, Study $study): RedirectResponse
    {
        $this->guardStudy($request, $study);
        $existing = $study->biopsyProcedure;
        if ($existing?->pauseComplete()) {
            return back()->withErrors(['error' => 'La pausa de seguridad ya confirmó estos datos; ya no se editan.']);
        }

        $system = $request->input('prior_classification_system');
        $data = $request->validate([
            'indication' => 'required|string|max:2000',
            'target_organ' => ['required', Rule::in(array_keys(BiopsyProcedure::ORGANS))],
            'target_site' => 'required|string|max:150',
            'laterality' => ['required', Rule::in(array_keys(BiopsyProcedure::LATERALITIES))],
            'prior_classification_system' => ['nullable', Rule::in(array_keys(BiopsyProcedure::CLASSIFICATIONS))],
            'prior_classification' => ['nullable', 'required_with:prior_classification_system',
                Rule::in(BiopsyProcedure::CLASSIFICATIONS[$system] ?? [])],
            'anticoagulant_status' => ['required', Rule::in(array_keys(BiopsyProcedure::ANTICOAGULANT_STATUS))],
            'anticoagulant_detail' => 'nullable|required_unless:anticoagulant_status,ninguno|string|max:255',
            'allergies' => 'nullable|string|max:255',
        ], [
            'anticoagulant_detail.required_unless' => 'Indica el fármaco y cuándo se suspendió (o por qué sigue activo).',
            'prior_classification.in' => 'La categoría no corresponde al sistema de clasificación elegido.',
        ]);

        $procedure = BiopsyProcedure::openFor($study);
        $procedure->fill([...$data, 'preprocedure_by' => Auth::id(), 'preprocedure_at' => Carbon::now()])->save();

        $this->audit($request, $study, 'BIOPSY_PREPROCEDURE', "Preprocedimiento de la biopsia {$procedure->folio}");

        return back()->with('success', 'Preprocedimiento guardado.');
    }

    /** Genera el consentimiento desde la plantilla legal (LegalDocument), pendiente de firma. */
    public function storeConsent(Request $request, Study $study): RedirectResponse
    {
        $this->guardStudy($request, $study);
        $procedure = $study->biopsyProcedure;
        if (! $procedure?->preprocedure_at) {
            return back()->withErrors(['error' => 'Primero registra el preprocedimiento: el consentimiento nombra el sitio y la lateralidad.']);
        }
        $existing = ConsentForm::where('study_id', $study->id)->where('type', BiopsyProcedure::CONSENT_TYPE)->get();
        if ($existing->contains(fn ($c) => $c->signed_at !== null)) {
            return back()->withErrors(['error' => 'El consentimiento de esta biopsia ya está firmado.']);
        }
        if ($existing->isNotEmpty()) {
            return back()->withErrors(['error' => 'Ya hay un consentimiento pendiente de firma.']);
        }

        $template = self::consentTemplate();
        $patient = $study->patient;
        $content = strtr($template->content, [
            '{centro}' => (string) brand('clinic_name'),
            '{paciente}' => (string) $patient?->full_name,
            '{procedimiento}' => (string) ($study->studyTypes->firstWhere('is_interventional', true)?->name ?? 'Biopsia guiada por imagen'),
            '{organo}' => BiopsyProcedure::ORGANS[$procedure->target_organ] ?? '',
            '{sitio}' => (string) $procedure->target_site,
            '{lateralidad}' => BiopsyProcedure::LATERALITIES[$procedure->laterality] ?? '',
            '{fecha}' => Carbon::now()->format('d/m/Y'),
        ])."\n\n(Plantilla «{$template->title}» v{$template->version})";

        $consent = ConsentForm::create([
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'created_by' => Auth::id(),
            'type' => BiopsyProcedure::CONSENT_TYPE,
            'content' => $content,
        ]);

        $this->audit($request, $study, 'BIOPSY_CONSENT_CREATE', "Consentimiento #{$consent->id} de la biopsia {$procedure->folio} (pendiente de firma)");

        return back()->with('success', 'Consentimiento generado (pendiente de firma).');
    }

    /**
     * Firma: el consentimiento tiene que ser de biopsia y de ESTE estudio (dentro del alcance de unidad,
     * guardStudy), y firmar es editar: la capturista, que solo agrega, no lo marca firmado. La marca en
     * sí (testigo + bitácora) es la de ProcedureClinicalController::markSigned.
     */
    public function signConsent(Request $request, Study $study, ConsentForm $consent)
    {
        $this->guardStudy($request, $study);
        abort_unless($consent->study_id === $study->id && $consent->type === BiopsyProcedure::CONSENT_TYPE, 404);
        Gate::authorize('editar');

        return app(ProcedureClinicalController::class)->markSigned($request, $consent);
    }

    // ── 3. Pausa de seguridad (bloqueante) ───────────────────────────────────

    public function savePause(Request $request, Study $study): RedirectResponse
    {
        $this->guardStudy($request, $study);
        $procedure = $study->biopsyProcedure;
        if (! $procedure?->preprocedure_at) {
            return back()->withErrors(['error' => 'La pausa confirma el preprocedimiento: regístralo primero.']);
        }
        if ($procedure->pauseComplete()) {
            return back()->withErrors(['error' => 'La pausa de seguridad ya se confirmó; es un registro inmutable.']);
        }

        $data = $request->validate(['items' => 'required|array', 'items.*' => 'boolean']);
        $items = collect($data['items'])->only(array_keys(SurgicalChecklist::BIOPSY_TIME_OUT));

        // El servidor verifica lo que se puede verificar: nadie confirma un consentimiento que no existe.
        if (! empty($items['consentimiento']) && ! $procedure->signedConsent()) {
            return back()->withErrors(['items.consentimiento' => 'No hay consentimiento firmado para esta biopsia.']);
        }
        if (! empty($items['lateralidad']) && ! $procedure->laterality) {
            return back()->withErrors(['items.lateralidad' => 'El preprocedimiento no tiene lateralidad registrada.']);
        }

        $checklist = SurgicalChecklist::firstOrNew(['study_id' => $study->id]);
        $current = $checklist->time_out ?? [];
        foreach ($items as $key => $done) {
            $was = $current[$key]['done'] ?? false;
            if ($done && ! $was) {
                $current[$key] = ['done' => true, 'by' => Auth::user()?->name, 'at' => Carbon::now()->toIso8601String()];
            } elseif (! $done && $was) {
                unset($current[$key]);
            }
        }
        $checklist->time_out = $current;
        $complete = $checklist->isBiopsyPauseComplete();
        $checklist->completed_at = $complete ? Carbon::now() : null;
        $checklist->save();

        $this->audit($request, $study, 'BIOPSY_SAFETY_PAUSE', "Pausa de seguridad de la biopsia {$procedure->folio}"
            .($complete ? ' (completa)' : ' ('.count($current).' de '.count(SurgicalChecklist::BIOPSY_TIME_OUT).')'));

        $this->syncStudyStatus($request, $procedure);

        return back()->with('success', $complete ? 'Pausa de seguridad completa: ya se pueden registrar muestras.' : 'Pausa de seguridad guardada.');
    }

    // ── 4. Nota del procedimiento (NOM-004) e insumos ────────────────────────

    /**
     * Upsert de la nota. Borrador = edita en sitio; FINALIZADA = inmutable y sellada: guardar de
     * nuevo crea la versión N+1 y la anterior queda is_current = NULL (nunca false).
     */
    public function saveNote(Request $request, Study $study): RedirectResponse
    {
        $this->guardStudy($request, $study);
        $procedure = $study->biopsyProcedure;
        if (! $procedure?->pauseComplete()) {
            return back()->withErrors(['error' => 'La nota del procedimiento requiere la pausa de seguridad completa.']);
        }

        $data = $request->validate([
            'structured' => 'required|array',
            'structured.guia' => ['nullable', Rule::in(array_keys(BiopsyProcedure::GUIDANCE))],
            'structured.tecnica' => 'nullable|string|max:5000',
            'structured.aguja' => 'nullable|string|max:100',
            'structured.pases' => 'nullable|integer|min:0|max:50',
            'structured.hallazgos' => 'nullable|string|max:5000',
            'structured.complicaciones' => 'nullable|string|max:2000',
            'structured.indicaciones' => 'nullable|string|max:2000',
            'finalize' => 'nullable|boolean',
        ]);
        $finalize = ! empty($data['finalize']);

        $structured = collect($data['structured'])->only(['guia', 'tecnica', 'aguja', 'pases', 'hallazgos', 'complicaciones', 'indicaciones'])->all();
        if ($finalize) {
            $missing = collect(['guia' => 'la guía', 'tecnica' => 'la técnica', 'hallazgos' => 'los hallazgos', 'complicaciones' => 'las complicaciones (o «Ninguna»)'])
                ->filter(fn ($label, $key) => trim((string) ($structured[$key] ?? '')) === '');
            if ($missing->isNotEmpty()) {
                return back()->withErrors(['error' => 'Para finalizar falta '.$missing->implode(', ').'.']);
            }
        }

        // Campos que llena el SERVIDOR: operador y consumo real de insumos del estudio.
        $structured['operador'] = $procedure->performer?->name ?? Auth::user()?->name;
        $structured['insumos'] = StudyMaterialConsumption::where('study_id', $study->id)->with('material:id,name,measure_unit')->get()
            ->map(fn ($m) => rtrim(rtrim(number_format((float) $m->quantity, 2, '.', ''), '0'), '.').' '.($m->material?->measure_unit ?: 'pza').' · '.$m->material?->name)
            ->implode("\n") ?: 'Sin insumos registrados';
        $content = ProcedureClinicalController::composeNoteContent(BiopsyProcedure::NOTE_TYPE, $structured);

        $note = DB::transaction(function () use ($study, $structured, $content, $finalize) {
            $current = ClinicalNote::where('study_id', $study->id)->where('type', BiopsyProcedure::NOTE_TYPE)
                ->where('is_current', true)->lockForUpdate()->first();

            if ($current && ! $current->finalized_at) {
                $current->fill(['content' => $content, 'structured' => $structured, 'user_id' => Auth::id()]);
                $note = $current;
            } else {
                // NOM-004: la finalizada no se toca; sale de vigencia y nace la versión siguiente.
                $current?->update(['is_current' => null]);
                $note = new ClinicalNote([
                    'patient_id' => $study->patient_id,
                    'study_id' => $study->id,
                    'user_id' => Auth::id(),
                    'type' => BiopsyProcedure::NOTE_TYPE,
                    'content' => $content,
                    'structured' => $structured,
                    'note_group' => $current?->note_group ?? (string) Str::uuid(),
                    'is_current' => true,
                    'version' => ($current?->version ?? 0) + 1,
                ]);
            }

            if ($finalize) {
                $note->finalized_at = Carbon::now();
                $note->approved_by = Auth::id();
            }
            $note->save();

            if ($finalize) {
                // Mismas llaves que ExpedienteController::finalizeNote: SealVerifier::PAYLOAD_KEYS.
                app(DocumentSealService::class)->seal($note, app(\App\Services\SealVerifier::class)->payloadFor($note));
            }

            return $note;
        });

        $this->audit($request, $study, $finalize ? 'BIOPSY_NOTE_FINALIZE' : ($note->version > 1 && $note->wasRecentlyCreated ? 'BIOPSY_NOTE_NEW_VERSION' : 'BIOPSY_NOTE_SAVE'),
            "Nota del procedimiento {$procedure->folio} (v{$note->version})");

        return back()->with('success', $finalize
            ? 'Nota finalizada y sellada: es inmutable; una corrección crea una nueva versión.'
            : 'Nota guardada (borrador).');
    }

    /** Insumos consumidos: reutiliza ProcedureClinicalController::syncMaterials (stock + bitácora). */
    public function syncMaterials(Request $request, Study $study)
    {
        $this->guardStudy($request, $study);

        return app(ProcedureClinicalController::class)->syncMaterials($request, $study->id);
    }

    // ── 5. Muestras rotuladas ────────────────────────────────────────────────

    public function storeSpecimen(Request $request, Study $study): RedirectResponse
    {
        $this->guardStudy($request, $study);
        $procedure = $study->biopsyProcedure;

        // BLOQUEANTE: sin pausa de seguridad completa no existe toma de muestra.
        if (! $procedure?->pauseComplete()) {
            return back()->withErrors(['error' => 'Sin pausa de seguridad completa no se puede registrar la toma de muestra.']);
        }

        $data = $request->validate([
            'fixative' => ['required', Rule::in(array_keys(BiopsySpecimen::FIXATIVES))],
            'site' => 'required|string|max:150',
            'laterality' => ['nullable', Rule::in(array_keys(BiopsyProcedure::LATERALITIES))],
            'cores' => 'nullable|integer|min:1|max:30',
            'description' => 'nullable|string|max:255',
        ]);

        $specimen = DB::transaction(function () use ($procedure, $data) {
            $sequence = (int) BiopsySpecimen::where('biopsy_procedure_id', $procedure->id)->lockForUpdate()->max('sequence') + 1;
            $specimen = BiopsySpecimen::create([
                ...$data,
                'laterality' => $data['laterality'] ?? $procedure->laterality,
                'biopsy_procedure_id' => $procedure->id,
                'sequence' => $sequence,
                'code' => "{$procedure->folio}-{$sequence}",
                'collected_by' => Auth::id(),
                'collected_at' => Carbon::now(),
            ]);

            // El operador del procedimiento es quien toma la primera muestra.
            if (! $procedure->performed_at) {
                $procedure->update(['performed_by' => Auth::id(), 'performed_at' => $specimen->collected_at]);
            }

            return $specimen;
        });

        $this->audit($request, $study, 'BIOPSY_SPECIMEN', "Muestra {$specimen->code} registrada");

        $this->syncStudyStatus($request, $procedure);

        return back()->with('success', "Muestra {$specimen->code} registrada.");
    }

    /**
     * Anula una muestra registrada por error. Nunca se borra: queda con quién, cuándo y por qué
     * (también en audit_log); su etiqueta y la hoja de envío la marcan ANULADA y deja de contar
     * para el envío, la etapa y el tablero. Su código no se reutiliza.
     */
    public function voidSpecimen(Request $request, Study $study, BiopsySpecimen $specimen): RedirectResponse
    {
        $this->guardStudy($request, $study);
        $procedure = $study->biopsyProcedure;
        abort_unless($procedure && $specimen->biopsy_procedure_id === $procedure->id, 404);
        if ($specimen->isVoided()) {
            return back()->withErrors(['error' => "La muestra {$specimen->code} ya está anulada."]);
        }
        // Solo antes de que exista un resultado de patología vigente para su envío (422 en JSON;
        // redirección con el error en las visitas de Inertia).
        if ($specimen->hasCurrentResult()) {
            throw ValidationException::withMessages(['error' => "La muestra {$specimen->code} ya tiene un resultado de patología vigente: "
                .'no se puede anular. Si el resultado no le corresponde, captura la corrección del resultado.']);
        }

        $data = $request->validate(['reason' => 'required|string|min:5|max:255'], [
            'reason.required' => 'Escribe el motivo de la anulación.',
            'reason.min' => 'El motivo debe explicar el error (mínimo 5 caracteres).',
        ]);

        $specimen->update(['voided_at' => Carbon::now(), 'voided_by' => Auth::id(), 'void_reason' => $data['reason']]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'BIOPSY_SPECIMEN_VOID',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'model_type' => BiopsySpecimen::class,
            'model_id' => $specimen->id,
            'description' => "Muestra {$specimen->code} anulada: {$data['reason']}",
            'old_values' => ['voided_at' => null],
            'new_values' => ['voided_at' => $specimen->voided_at->toIso8601String(), 'voided_by' => Auth::id(), 'void_reason' => $data['reason']],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $this->syncStudyStatus($request, $procedure);

        return back()->with('success', "Muestra {$specimen->code} anulada.");
    }

    // ── 7. Correlación radio-patológica ──────────────────────────────────────

    public function storeCorrelation(Request $request, Study $study): RedirectResponse
    {
        $this->guardStudy($request, $study);
        $procedure = $study->biopsyProcedure;
        $result = $procedure?->currentResult;
        if (! $result) {
            return back()->withErrors(['error' => 'No hay resultado histopatológico que correlacionar.']);
        }

        $system = $procedure->prior_classification_system;
        $data = $request->validate([
            'concordance' => ['required', Rule::in(array_keys(RadpathCorrelation::CONCORDANCE))],
            'final_category' => $system
                ? ['nullable', Rule::in(BiopsyProcedure::CLASSIFICATIONS[$system])]
                : ['nullable', 'string', 'max:20'],
            'recommendation' => ['required', Rule::in(array_keys(RadpathCorrelation::RECOMMENDATIONS))],
            'rationale' => 'nullable|string|max:5000',
            'follow_up_due_on' => 'nullable|date|after_or_equal:today',
        ]);

        if ($result->category === 'no_diagnostico' && $data['concordance'] !== 'no_diagnostica') {
            return back()->withErrors(['concordance' => 'Un resultado no diagnóstico solo admite correlación «No diagnóstica».']);
        }
        if (in_array($data['concordance'], RadpathCorrelation::NEEDS_ACTION, true)
            && ! in_array($data['recommendation'], RadpathCorrelation::ACTION_RECOMMENDATIONS, true)) {
            return back()->withErrors(['recommendation' => 'Una correlación discordante o no diagnóstica exige recomendar rebiopsia o revisión.']);
        }

        $due = $data['follow_up_due_on'] ?? null;
        if (! $due && $data['recommendation'] !== 'alta') {
            $due = Carbon::today()->addDays(RadpathCorrelation::DEFAULT_DUE_DAYS[$data['recommendation']])->toDateString();
        }

        $correlation = DB::transaction(function () use ($procedure, $result, $data, $due) {
            $previous = RadpathCorrelation::where('biopsy_procedure_id', $procedure->id)->where('is_current', true)->lockForUpdate()->first();
            $previous?->update(['is_current' => null]);

            $correlation = RadpathCorrelation::create([
                ...$data,
                'follow_up_due_on' => $due,
                'biopsy_procedure_id' => $procedure->id,
                'pathology_result_id' => $result->id,
                'signed_by' => Auth::id(),
                'signed_at' => Carbon::now(),
                'is_current' => true,
                'version' => ($previous?->version ?? 0) + 1,
            ]);

            // Una correlación nueva reemplaza la anterior: su notificación y su recomendación se
            // vuelven a cumplir (el historial queda en audit_log).
            if ($previous) {
                $procedure->update([
                    'patient_notified_at' => null, 'notified_by' => null, 'notification_channel' => null,
                    'recommendation_done_at' => null, 'recommendation_done_by' => null, 'recommendation_note' => null,
                ]);
            }

            // Payload registrado en SealVerifier::PAYLOAD_KEYS (RadpathCorrelation::sealPayload).
            app(DocumentSealService::class)->seal($correlation, app(\App\Services\SealVerifier::class)->payloadFor($correlation));

            return $correlation;
        });

        $this->audit($request, $study, 'BIOPSY_CORRELATION', "Correlación radio-patológica {$procedure->folio} v{$correlation->version}: "
            .RadpathCorrelation::CONCORDANCE[$correlation->concordance].' → '.RadpathCorrelation::RECOMMENDATIONS[$correlation->recommendation]);

        $this->syncStudyStatus($request, $procedure);

        return back()->with('success', 'Correlación firmada y sellada.');
    }

    // ── 8. Notificación al paciente y cumplimiento de la recomendación ──────

    public function notifyPatient(Request $request, Study $study): RedirectResponse
    {
        $this->guardStudy($request, $study);
        $procedure = $study->biopsyProcedure;
        if (! $procedure?->currentCorrelation) {
            return back()->withErrors(['error' => 'Se notifica al paciente después de la correlación radio-patológica.']);
        }
        if ($procedure->patient_notified_at) {
            return back()->withErrors(['error' => 'La notificación al paciente ya está registrada.']);
        }

        $data = $request->validate([
            'channel' => ['required', Rule::in(array_keys(BiopsyProcedure::NOTIFICATION_CHANNELS))],
            'notified_at' => 'nullable|date|before_or_equal:now',
        ]);

        $procedure->update([
            'patient_notified_at' => $data['notified_at'] ?? Carbon::now(),
            'notified_by' => Auth::id(),
            'notification_channel' => $data['channel'],
        ]);

        $this->audit($request, $study, 'BIOPSY_PATIENT_NOTIFIED', "Paciente notificado del resultado {$procedure->folio} ("
            .BiopsyProcedure::NOTIFICATION_CHANNELS[$data['channel']].')');

        $this->syncStudyStatus($request, $procedure);

        return back()->with('success', 'Notificación al paciente registrada.');
    }

    public function completeRecommendation(Request $request, Study $study): RedirectResponse
    {
        $this->guardStudy($request, $study);
        $procedure = $study->biopsyProcedure;
        $correlation = $procedure?->currentCorrelation;
        if (! $correlation || $correlation->recommendation === 'alta') {
            return back()->withErrors(['error' => 'No hay una recomendación pendiente de cumplir.']);
        }
        if ($procedure->recommendation_done_at) {
            return back()->withErrors(['error' => 'La recomendación ya está registrada como cumplida.']);
        }

        $data = $request->validate([
            'note' => 'required|string|max:255',
            'done_at' => 'nullable|date|before_or_equal:now',
        ]);

        $procedure->update([
            'recommendation_done_at' => $data['done_at'] ?? Carbon::now(),
            'recommendation_done_by' => Auth::id(),
            'recommendation_note' => $data['note'],
        ]);

        $this->audit($request, $study, 'BIOPSY_RECOMMENDATION_DONE', "Recomendación cumplida {$procedure->folio}: {$data['note']}");

        $this->syncStudyStatus($request, $procedure);

        return back()->with('success', 'Recomendación registrada como cumplida.');
    }

    // ── Utilidades ───────────────────────────────────────────────────────────

    /** Plantilla legal del consentimiento (editable en Doc. Legales; se crea si falta). */
    public static function consentTemplate(): LegalDocument
    {
        return LegalDocument::firstOrCreate(['code' => self::CONSENT_TEMPLATE_CODE], [
            'title' => 'Consentimiento informado para biopsia guiada por imagen',
            'version' => 1,
            'active' => true,
            'content' => "Yo, {paciente}, autorizo al personal médico de {centro} a realizarme el procedimiento «{procedimiento}» "
                ."sobre {organo}, {sitio}, lateralidad: {lateralidad}.\n\n"
                ."Se me explicó en qué consiste la toma de muestra guiada por imagen, su objetivo diagnóstico y sus alternativas. "
                ."Entiendo que sus riesgos más frecuentes son dolor, hematoma y sangrado en el sitio de punción; con menor frecuencia, "
                ."infección, reacción vasovagal o, según el órgano, neumotórax. Entiendo también que la muestra puede resultar "
                ."insuficiente para diagnóstico y que en ese caso podría recomendarse repetir el procedimiento.\n\n"
                ."Declaré mis alergias y los medicamentos anticoagulantes o antiagregantes que tomo. Autorizo el envío de la muestra "
                ."al laboratorio de patología y el tratamiento de mis datos conforme al aviso de privacidad. Fecha: {fecha}.",
        ]);
    }

    private function stagePayload(BiopsyStage $stage): array
    {
        return [
            'value' => $stage->value,
            'label' => $stage->label(),
            'tone' => $stage->tone(),
            'responsible' => $stage->responsible(),
            'next' => $stage->nextStep(),
        ];
    }

    private function overdueDays(Request $request): int
    {
        return max(1, min(90, (int) $request->input('dias', BiopsySafetyBoard::DEFAULT_OVERDUE_DAYS)));
    }
}
