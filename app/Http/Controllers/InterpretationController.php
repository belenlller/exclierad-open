<?php

namespace App\Http\Controllers;

use App\Models\Study;
use App\Models\StudyType;
use App\Models\Interpretation;
use App\Models\Material;
use App\Models\MaterialStock;
use App\Models\AuditLog;
use App\Models\ResultToken;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Mail\InterpretationResultMail;
use App\Services\InterpretationPdfService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;

class InterpretationController extends Controller
{
    /**
     * Estados de "trabajo" previos a la aprobación: desde cualquiera de ellos se puede avanzar al
     * guardar/aprobar una interpretación. (EN_ESPERA se conserva por datos heredados aún sin migrar.)
     */
    /** Valor del filtro «Médico que interpreta» para los estudios sin radiólogo asignado. */
    public const UNASSIGNED = 'sin-asignar';

    private const PRE_APPROVAL_STATES = [
        StudyStatus::AGENDADO, StudyStatus::EN_PROCESO, StudyStatus::EN_ESPERA,
        StudyStatus::REVISADO, StudyStatus::EN_REVISION,
    ];

    /**
     * Display a list of studies for interpretations.
     */
    public function index(Request $request): Response
    {
        $user = Auth::user();

        // Filters
        $startDate = $request->input('start_date', Carbon::today()->toDateString());
        $endDate = $request->input('end_date', Carbon::today()->toDateString());
        $search = $request->input('search');
        $medicoId = $request->input('medico_id');
        $status = $request->input('status');
        $patientId = $request->input('patient_id'); // paciente seleccionado del autocomplete

        // Búsqueda desacoplada de la fecha (igual que Worklist): con búsqueda y sin
        // fechas explícitas, se busca en todo el histórico. "Limpiar fechas" manda
        // start_date/end_date vacíos explícitos → histórico completo.
        // Si se eligió un PACIENTE, se muestran TODOS sus estudios sin filtro de fecha
        // (tiene estudios de múltiples fechas).
        $hasExplicitDates = $request->filled('start_date') || $request->filled('end_date');
        $clearedDates = $request->has('start_date') && ! $request->filled('start_date');
        $applyDateFilter = ! $patientId && ! $clearedDates && (! $search || $hasExplicitDates);

        // Bandeja del RIS: estudios interpretables. NUNCA agendados (el paciente aún
        // no está en el edificio — requisito PDF punto 7) ni cancelados.
        // `studyTypes.modality:id,code`: la pestaña «Ilustración para paciente» solo aparece en estudios MG.
        $query = Study::with(['patient', 'patient.allergies', 'studyTypes.materials:id,name', 'studyTypes.modality:id,code', 'branch', 'doctor:id,name',
            // Una interpretación vigente por servicio + las prácticas de residentes (el historial no viaja).
            'interpretations' => fn ($q) => $q->where(fn ($w) => $w->where('is_current', true)->orWhere('kind', 'practica')),
            'interpretations.studyType',
            'anesthesiaRecord', 'surgicalChecklist', 'consentForms', 'nursingRecords.nurse:id,name', 'surgicalNote.author:id,name',
            'materialConsumptions.material:id,name', 'diagnoses', 'currentBedAssignment.bed:id,name,area',
            'kardex.meds', 'surgery',
            'interpretations.user:id,name', 'interpretations.reviewer:id,name', 'interpretations.approver:id,name',
            'clinicalNotes' => fn ($q) => $q->where('is_current', true)
                ->whereIn('type', \App\Http\Controllers\ProcedureClinicalController::EXPEDIENTE_QX_NOTE_TYPES)
                ->with('author:id,name')->orderByDesc('created_at'),
            'prescriptions' => fn ($q) => $q->where('is_current', true)
                ->with('prescriber:id,name')->orderByDesc('created_at')])
            // Bandeja médica: solo estudios que PASARON el registro de recepción (no Agendados) y no
            // cancelados. Los AGENDADO son citas/registros que recepción aún no procesa → fuera de la
            // estación médica; al registrarlos recepción pasan a EN_PROCESO y aparecen aquí.
            ->whereNotIn('status', [StudyStatus::CANCELADO->value, StudyStatus::AGENDADO->value]);

        // Scoping por unidad (fuente única): casado a su unidad si no ve todas.
        // El médico referente (MF-03) ve lo que envió en cualquier sede.
        $branchId = \App\Support\AccountScope::ignoresBranch($user) ? null : $user->scopedBranch($request->input('branch_id'));
        if ($branchId) {
            $query->where('branch_id', $branchId);
        }
        // Cuentas externas: la Dependencia, su convenio (MF-04); el médico referente, lo que envió (MF-03).
        \App\Support\AccountScope::apply($query, $user);

        if ($applyDateFilter && $startDate) {
            \App\Support\DayRange::from($query, 'study_date', $startDate);
        }
        if ($applyDateFilter && $endDate) {
            \App\Support\DayRange::until($query, 'study_date', $endDate);
        }

        // Paciente seleccionado del autocomplete → todos sus estudios.
        if ($patientId) {
            $query->where('patient_id', $patientId);
        } elseif ($search) {
            // Nombre en cualquier orden y sin acentos (BM-01).
            $query->whereHas('patient', fn ($q) => $q->buscar($search));
        }

        // Filtro por médico que interpreta; «sin asignar» muestra
        // lo que todavía no tiene radiólogo.
        if ($medicoId === self::UNASSIGNED) {
            $query->whereNull('radiologist_id');
        } elseif ($medicoId) {
            $query->where('radiologist_id', $medicoId);
        }

        // Filtro "solo mis asignados": el radiólogo sin el permiso "Ver todos los procedimientos"
        // (scope.todos_estudios) solo ve los procedimientos donde es el radiólogo asignado. Por línea base
        // lo tienen el médico radiólogo (como en el sistema anterior), maestro, residente y admin; el
        // médico externo no. Técnico/recepción no son radiólogos y quedan fuera de este candado.
        $radiologistRoles = [UserRole::MEDICO, UserRole::DOCTOR_EXTERNO,
            UserRole::RADIOLOGO_MAESTRO, UserRole::RADIOLOGO_RESIDENTE];
        if (in_array($user->role, $radiologistRoles, true) && ! $user->seesAllStudies()) {
            $query->where('radiologist_id', $user->id);
        }

        if ($status) {
            $query->where('status', $status);
        }

        // PA-14: el texto preliminar lo ven quien lo escribe y quien redacta el reporte (no Dependencia).
        if ($user->can('escribir-preliminar') || $user->can('escribir-interpretacion')) {
            $query->with('preliminaries.user:id,name');
        }

        $studies = $query->orderBy('study_date', 'desc')->get();
        // H-004 en la bandeja: quien solo consulta (Recepción, Dependencia) recibe lo aprobado; los
        // borradores y las prácticas no viajan a su navegador (InterpretationPolicy::view decide).
        $readsDraftsAnyway = $user->can('escribir-interpretacion');
        // Una pestaña por servicio; un texto en HTML viaja saneado (nunca crudo).
        $studies->each(function (Study $study) use ($user, $readsDraftsAnyway) {
            if (! $readsDraftsAnyway) {
                $study->setRelation('interpretations', $study->interpretations
                    ->filter(fn (Interpretation $i) => $user->can('view', $i))->values());
            }
            $study->append(['report_services']);
            $study->interpretations->each->prepareForScreen();
        });
        // Médico referente (numerales 14 y 66): la bandeja le entrega el texto de sus informes aprobados;
        // la bitácora anota de qué estudios (el PDF ya se anota aparte como INTERPRETATION_PDF_VIEW).
        if (\App\Support\ReferrerImaging::isReferrer($user)) {
            $withReports = $studies->filter(fn (Study $s) => $s->interpretations->isNotEmpty())
                ->pluck('id')->all();
            if ($withReports !== []) {
                \App\Support\ReferrerImaging::record($request, $user, \App\Support\ReferrerImaging::ACTION_REPORTS, null, null,
                    'Consulta de informes aprobados por el médico referente', ['study_ids' => $withReports]);
            }
        }
        $materials = Material::where('active', true)->get();

        // Catálogos de filtro: médicos que interpretan + estados visibles en la bandeja
        // (todos menos Cancelado, que está excluido). Incluye Agendado (estado de entrada).
        $radiologists = \App\Models\User::where('role', UserRole::MEDICO)
            ->where('active', true)->get(['id', 'name']);
        $statuses = collect(StudyStatus::cases())
            ->reject(fn ($s) => $s === StudyStatus::CANCELADO)
            ->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()])
            ->values();

        return Inertia::render('Interpretations', [
            'studies' => $studies,
            'materials' => $materials,
            'radiologists' => $radiologists,
            'statuses' => $statuses,
            'checklistItems' => \App\Models\SurgicalChecklist::ITEMS,
            'consentTypes' => \App\Models\ConsentForm::TYPES,
            // Etiquetas para MOSTRAR (incluye tipos que solo crea su módulo, p. ej. la ilustración).
            'consentTypeLabels' => \App\Models\ConsentForm::labels(),
            // Qué tipos puede generar y marcar firmados ESTE usuario desde la pestaña genérica (la regla
            // real está en ConsentFormPolicy; esto solo evita ofrecer botones que el servidor rechaza).
            'consentPermissions' => $this->consentPermissions($user),
            'surgicalNoteTypes' => collect(\App\Models\ClinicalNote::TYPES)
                ->only(\App\Models\ClinicalNote::SURGICAL_TYPES),
            // Etiquetas de las notas del Expediente Quirúrgico (ingreso/preop/postop/evolución).
            'expedienteNoteTypes' => collect(\App\Models\ClinicalNote::TYPES)
                ->only(\App\Http\Controllers\ProcedureClinicalController::EXPEDIENTE_QX_NOTE_TYPES),
            // Esquemas NOM-004 de campos por tipo de nota + campos de signos vitales.
            'expedienteNoteSchemas' => \App\Http\Controllers\ProcedureClinicalController::NOTE_SCHEMAS,
            'vitalsFields' => \App\Http\Controllers\ProcedureClinicalController::VITALS_FIELDS,
            'kardexRoutes' => \App\Http\Controllers\ProcedureClinicalController::KARDEX_ROUTES,
            // Catálogos de personal quirúrgico para los selects de equipo en Notas Qx.
            'surgeonsCat' => \App\Models\Surgeon::active()->orderBy('name')->get(['id', 'name']),
            'anesthesiologistsCat' => \App\Models\Anesthesiologist::active()->orderBy('name')->get(['id', 'name']),
            'nursesCat' => \App\Models\Nurse::active()->orderBy('name')->get(['id', 'name']),
            'diagnosisKinds' => \App\Models\StudyDiagnosis::KINDS,
            'availableBeds' => \App\Models\Bed::active()->where('status', 'disponible')
                ->with('branch:id,name')->orderBy('branch_id')->orderBy('name')->get(['id', 'branch_id', 'name', 'area']),
            'canWriteNotes' => \Illuminate\Support\Facades\Gate::allows('escribir-nota-clinica'),
            'canCancel' => \Illuminate\Support\Facades\Gate::allows('cancelar-estudio'),
            // Aprobación (la regla real vive en InterpretationPolicy::approve; esto es solo UX).
            'approval' => [
                'supervisor' => \Illuminate\Support\Facades\Gate::allows('supervisar-interpretaciones'),
                'has_signature' => \App\Support\UserSignature::exists($user),
            ],
            // Dictado local (whisper.cpp en el servidor): el front muestra los comandos de voz.
            'dictationLocal' => \App\Domain\Ai\Services\LocalDictationService::enabled(),
            // Bandeja personalizable por el radiólogo (cédula 114): campos, orden y filtros guardados, solo los suyos.
            'listPrefs' => \App\Http\Controllers\ListPreferenceController::forUser($user, 'interpretaciones'),
            'filters' => [
                'start_date' => $applyDateFilter ? $startDate : '',
                'end_date' => $applyDateFilter ? $endDate : '',
                'search' => $search,
                'medico_id' => $medicoId,
                'status' => $status,
                'patient_id' => $patientId ? (int) $patientId : null,
                // Nombre del paciente seleccionado (para mostrar el chip al recargar).
                'patient_label' => $patientId ? optional(\App\Models\Patient::find($patientId))->full_name : null,
            ],
            // Flash de sesión (mismo patrón que Inventory/Agenda) para confirmar el envío de resultados.
            'successMessage' => session('success'),
            'errorMessage' => session('error'),
            // Hospital Escuela: logros recién desbloqueados → la UI dispara confeti + aviso.
            'unlockedAchievements' => session('unlocked', []),
        ]);
    }

    /** @return array<string, array{create: bool, sign: bool}> */
    private function consentPermissions(\App\Models\User $user): array
    {
        $gate = \Illuminate\Support\Facades\Gate::forUser($user);
        $out = [];
        foreach (array_keys(\App\Models\ConsentForm::labels()) as $type) {
            $moduleOnly = \App\Models\ConsentForm::isModuleOnly($type);
            $typeGate = \App\Models\ConsentForm::TYPE_GATES[$type] ?? null;
            $typeOk = ! $typeGate || $gate->allows($typeGate);
            $out[$type] = [
                'create' => ! $moduleOnly && $typeOk,
                'sign' => ! $moduleOnly && $typeOk && $gate->allows('editar'),
            ];
        }

        return $out;
    }

    /**
     * Save/update the interpretation report text.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'study_id' => 'required|exists:studies,id',
            'study_type_id' => 'required|exists:study_types,id',
            'text' => 'required|string',
            'tecnica' => 'nullable|string',
            'impresion' => 'nullable|string',
            'diagnoses' => 'nullable|array', // [{code_system, code, description, is_primary, medical_catalog_id}]
            'draft_seconds' => 'nullable|integer|min:0', // cronómetro no invasivo
            'used_template' => 'nullable|boolean',       // si partió de una plantilla (logros)
            'practice_source_id' => 'nullable|exists:interpretations,id', // práctica adoptada por el maestro
        ]);

        $studyId = $validated['study_id'];
        $studyTypeId = $validated['study_type_id'];
        $user = Auth::user();
        // Matriz 2, renglones 14 y 25: un servicio combinado se informa en el informe principal.
        if ($group = \App\Domain\Informes\ReportGroups::memberGroup((int) $studyId, (int) $studyTypeId)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'study_type_id' => "Este servicio se informa en el informe combinado del folio #{$group->primary_study_id}.",
            ]);
        }
        // Matriz 2, renglón 60: el editor manda HTML; se guarda saneado y solo con imágenes del estudio (o de los combinados).
        $validated['text'] = \App\Support\Informes\ReportImages::cleanForStorage($validated['text'],
            \App\Domain\Informes\ReportGroups::studyIdsFor((int) $studyId, (int) $studyTypeId));
        // La unidad del estudio debe tener la interpretación encendida (también para quien ve todas).
        $this->ensureBranchModule(Study::whereKey($studyId)->value('branch_id'), \App\Enums\BranchModule::INTERPRETACION, 'study_id');

        // Una interpretación por servicio DEL estudio (o por el que ya tiene reporte, p. ej. importado).
        $belongs = DB::table('study_study_type')->where('study_id', $studyId)->where('study_type_id', $studyTypeId)->exists()
            || Interpretation::where('study_id', $studyId)->where('study_type_id', $studyTypeId)->exists();
        if (! $belongs) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'study_type_id' => 'El servicio no pertenece a este estudio.',
            ]);
        }
        // Hospital Escuela: el residente genera interpretaciones de PRÁCTICA (no firma, no oficial).
        $isPractice = $user->role === UserRole::RADIOLOGO_RESIDENTE;

        $payload = [
            'text' => $validated['text'],
            'tecnica' => $validated['tecnica'] ?? null,
            'impresion' => $validated['impresion'] ?? null,
            'diagnoses' => $validated['diagnoses'] ?? null,
            'draft_seconds' => $validated['draft_seconds'] ?? null,
            'used_template' => $validated['used_template'] ?? false,
        ];
        // El maestro puede ADOPTAR la práctica de un residente como base de la oficial (sin reescribir).
        if (! $isPractice && ! empty($validated['practice_source_id'])) {
            $payload['practice_source_id'] = $validated['practice_source_id'];
        }

        DB::transaction(function () use ($studyId, $studyTypeId, $user, $payload, $isPractice) {
            if ($isPractice) {
                // Práctica: NO participa en la unicidad is_current (queda en NULL). Se edita en sitio
                // mientras NO esté calificada; una vez calificada se bloquea → la siguiente es nueva versión.
                $draft = Interpretation::where('study_id', $studyId)
                    ->where('study_type_id', $studyTypeId)
                    ->where('user_id', $user->id)
                    ->where('kind', 'practica')
                    ->whereNull('reviewed_at')
                    // Cédula 126: la transcripción firmada (nivel 1) ya no se toca; editar crea otra versión.
                    ->whereNull('transcription_signed_at')
                    ->orderByDesc('version')->first();

                if ($draft) {
                    $draft->update($payload);
                } else {
                    $maxVer = Interpretation::where('study_id', $studyId)
                        ->where('study_type_id', $studyTypeId)
                        ->where('user_id', $user->id)
                        ->where('kind', 'practica')->max('version') ?? 0;
                    Interpretation::create($payload + [
                        'study_id' => $studyId, 'study_type_id' => $studyTypeId,
                        'user_id' => $user->id, 'kind' => 'practica',
                        'is_current' => null, 'version' => $maxVer + 1, 'status' => 9,
                    ]);
                }
                // Máquina acordada: el residente guarda su práctica → estudio a REVISADO (revisado,
                // pendiente de un superior). Solo avanza desde los estados de trabajo previos a aprobar.
                $study = Study::find($studyId);
                if (in_array($study->status, self::PRE_APPROVAL_STATES, true)) {
                    $study->update(['status' => StudyStatus::REVISADO]);
                }
                return;
            }

            // Oficial: una sola vigente por (study, study_type), versionada (verdad del dominio §3).
            $existing = Interpretation::where('study_id', $studyId)
                ->where('study_type_id', $studyTypeId)
                ->where('kind', 'oficial')
                ->where('is_current', true)
                ->first();

            if ($existing) {
                $existing->update(['is_current' => null]);
                $version = $existing->version + 1;
            } else {
                // Sin vigente: sigue la numeración del historial.
                $version = (int) Interpretation::where('study_id', $studyId)->where('study_type_id', $studyTypeId)
                    ->where('kind', 'oficial')->max('version') + 1;
            }

            Interpretation::create($payload + [
                'study_id' => $studyId, 'study_type_id' => $studyTypeId,
                'user_id' => $user->id, 'kind' => 'oficial',
                'is_current' => true, 'version' => $version, 'status' => 9,
            ]);

            // Médico de planta / maestro guarda borrador → estudio a EN_REVISION (datos sin aprobar).
            $study = Study::find($studyId);
            if (in_array($study->status, self::PRE_APPROVAL_STATES, true)) {
                $study->update(['status' => StudyStatus::EN_REVISION]);
            }
        });

        // Gamificación: recalcular en CADA guardado del residente (no solo al crear) para que los
        // logros se disparen cuando ya cumple los mínimos de calidad. Devuelve logros nuevos → confeti.
        $unlocked = [];
        if ($isPractice) {
            $svc = app(\App\Services\ResidentStatsService::class);
            $svc->refresh($user->id);
            $unlocked = collect($svc->newlyUnlocked)
                ->map(fn ($a) => ['name' => $a->name, 'icon' => $a->icon, 'tier' => $a->tier, 'points' => $a->points])
                ->values()->all();
        }

        return redirect()->back()
            ->with('success', $isPractice ? 'Interpretación de práctica guardada.' : 'Interpretación guardada como borrador.')
            ->with('unlocked', $unlocked);
    }

    /**
     * PA-14: texto preliminar del técnico o Recepción. Es un texto aparte: no
     * crea interpretación, no se aprueba, no sale en el PDF ni cambia el estado del estudio (MF-02);
     * el radiólogo lo usa de base.
     */
    public function storePreliminary(Request $request)
    {
        $validated = $request->validate([
            'study_id' => 'required|exists:studies,id',
            'study_type_id' => 'required|exists:study_types,id',
            'text' => 'required|string|max:20000',
        ]);
        $study = Study::findOrFail($validated['study_id']);
        $this->ensureBranch($study->branch_id, 404);
        $this->ensureBranchModule($study->branch_id, \App\Enums\BranchModule::INTERPRETACION);

        if (! DB::table('study_study_type')->where('study_id', $study->id)->where('study_type_id', $validated['study_type_id'])->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['study_type_id' => 'El servicio no pertenece a este estudio.']);
        }
        if (in_array($study->status, [StudyStatus::AGENDADO, StudyStatus::CANCELADO], true)) {
            return redirect()->back()->withErrors(['error' => 'El estudio aún no está registrado o está cancelado.']);
        }
        $approved = Interpretation::where('study_id', $study->id)->where('study_type_id', $validated['study_type_id'])
            ->where('kind', 'oficial')->where('is_current', true)->where('status', StudyStatus::APROBADO->value)->exists();
        if ($approved) {
            return redirect()->back()->withErrors(['error' => 'El reporte de este servicio ya está aprobado.']);
        }

        DB::transaction(function () use ($request, $study, $validated) {
            $prelim = \App\Models\InterpretationPreliminary::updateOrCreate(
                ['study_id' => $study->id, 'study_type_id' => $validated['study_type_id']],
                ['text' => $validated['text'], 'user_id' => Auth::id()],
            );
            // MF-02: el preliminar NO cambia el estado del estudio. «En revisión» significa que hay
            // borrador del médico (lo pone storeInterpretation); la bandeja marca «Preliminar» aparte.
            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'INTERPRETATION_PRELIMINARY_SAVE',
                'patient_id' => $study->patient_id,
                'study_id' => $study->id,
                'model_type' => \App\Models\InterpretationPreliminary::class,
                'model_id' => $prelim->id,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return redirect()->back()->with('success', 'Texto preliminar guardado. El radiólogo lo verá al interpretar.');
    }

    /**
     * Califica (0-100) la interpretación de PRÁCTICA de un residente — doble interpretación.
     * Solo el maestro (gestionar-docencia). Si el maestro entrega texto corregido, este se
     * registra como la interpretación OFICIAL v2, preservando ambas (NOM-004: nada se sobrescribe).
     */
    public function grade(Request $request, $id)
    {
        if (! \Illuminate\Support\Facades\Gate::allows('gestionar-docencia')) {
            abort(403);
        }

        $validated = $request->validate([
            'grade' => 'required|integer|min:0|max:100',
            'corrective_note' => 'nullable|string',
            'corrected_text' => 'nullable|string',
            'corrected_tecnica' => 'nullable|string',
            'corrected_impresion' => 'nullable|string',
            'corrected_diagnoses' => 'nullable|array',
        ]);

        $practice = Interpretation::where('kind', 'practica')->findOrFail($id);
        $maestro = Auth::user();

        DB::transaction(function () use ($practice, $maestro, $validated) {
            $practice->update([
                'grade' => $validated['grade'],
                'corrective_note' => $validated['corrective_note'] ?? null,
                'reviewed_by' => $maestro->id,
                'reviewed_at' => Carbon::now(),
            ]);

            // Doble interpretación: el texto corregido del maestro se vuelve la OFICIAL v2.
            if (! empty($validated['corrected_text'])) {
                $existing = Interpretation::where('study_id', $practice->study_id)
                    ->where('study_type_id', $practice->study_type_id)
                    ->where('kind', 'oficial')->where('is_current', true)->first();
                $version = $existing ? $existing->version + 1 : 1;
                if ($existing) {
                    $existing->update(['is_current' => null]);
                }

                Interpretation::create([
                    'study_id' => $practice->study_id,
                    'study_type_id' => $practice->study_type_id,
                    'user_id' => $maestro->id,
                    'text' => $validated['corrected_text'],
                    'tecnica' => $validated['corrected_tecnica'] ?? $practice->tecnica,
                    'impresion' => $validated['corrected_impresion'] ?? $practice->impresion,
                    'diagnoses' => $validated['corrected_diagnoses'] ?? $practice->diagnoses,
                    'kind' => 'oficial', 'is_current' => true, 'version' => $version,
                    'status' => 9, 'practice_source_id' => $practice->id,
                ]);

                $study = Study::find($practice->study_id);
                if ($study->status == StudyStatus::EN_PROCESO) {
                    $study->update(['status' => StudyStatus::EN_REVISION]);
                }
            }

            // Gamificación (Fase 3): la calificación recalcula stats y dispara logros/anti-logros.
            app(\App\Services\ResidentStatsService::class)->recordGrade($practice->fresh());
        });

        return redirect()->back()->with('success', "Práctica calificada: {$validated['grade']}/100.");
    }

    /**
     * Aprueba (firma) la versión vigente de la interpretación de UN servicio.
     *
     * Solo el radiólogo asignado o un supervisor (InterpretationPolicy::approve), y solo con la
     * confirmación explícita de que su firma y cédula quedan impresas. NOM-004: se aprueba una sola
     * vez; una versión aprobada no se vuelve a tocar (corregir = guardar una versión nueva).
     */
    public function approve(Request $request, $id)
    {
        $interpretation = Interpretation::with(['study', 'studyType'])->findOrFail($id);
        $this->authorize('approve', $interpretation);
        $this->ensureBranchModule($interpretation->study?->branch_id, \App\Enums\BranchModule::INTERPRETACION, 'error');

        $request->validate(
            ['signature_ack' => 'accepted'],
            ['signature_ack.accepted' => 'Confirma que tu firma y cédula quedarán impresas en el reporte.'],
        );

        if ($interpretation->kind === 'practica' || ! $interpretation->is_current) {
            return redirect()->back()->with('error', 'Solo se aprueba la versión vigente del reporte oficial.');
        }
        if ((int) $interpretation->status === StudyStatus::APROBADO->value) {
            return redirect()->back()->with('error', 'Este reporte ya está aprobado. Para corregirlo, guarda una versión nueva.');
        }
        // Cédula 127: con doble lectura, el reporte se firma con dos lecturas concordantes o con la de un
        // tercer médico que valida a una de las dos.
        $doubleReading = \App\Domain\Informes\DoubleReading::state($interpretation->study_id, $interpretation->study_type_id);
        if (! $doubleReading['can_sign']) {
            return redirect()->back()->with('error', "Doble lectura: {$doubleReading['label']}. El reporte se firma con dos lecturas concordantes o con la validación de un tercer médico.");
        }
        // Quién firma el informe con doble lectura: un lector que cuenta para la categoría final o el maestro.
        if ($doubleReading['required'] && ! \App\Domain\Informes\SigningProfile::canSignDoubleRead(Auth::user(), $doubleReading)) {
            return redirect()->back()->with('error', 'Doble lectura: firma uno de los médicos cuya lectura quedó como final o un radiólogo maestro.');
        }

        // Matriz 2, renglones 14 y 25: el servicio combinado se firma en el informe principal.
        if ($group = \App\Domain\Informes\ReportGroups::memberGroup((int) $interpretation->study_id, (int) $interpretation->study_type_id)) {
            return redirect()->back()->with('error', "Este servicio se firma en el informe combinado del folio #{$group->primary_study_id}.");
        }
        // Matriz 2, renglón 60: triple firma por servicio (elaboración, revisión y aprobación).
        if ($signatureBlocker = \App\Domain\Informes\SigningProfile::approvalBlocker(Auth::user(), $interpretation->loadMissing('practiceSource'))) {
            return redirect()->back()->with('error', $signatureBlocker);
        }

        DB::transaction(function () use ($interpretation, $request, $doubleReading) {
            $interpretation->update([
                'status' => 11, // Aprobado
                'approved_at' => Carbon::now(),
                'approved_by' => Auth::id(), // quien APRUEBA (puede no ser el autor)
            ]);

            // Sello criptográfico del contenido aprobado (cadena tamper-evident).
            // Llaves del payload: SealVerifier::PAYLOAD_KEYS (una sola fuente para sellar y verificar).
            app(\App\Services\DocumentSealService::class)->seal($interpretation, app(\App\Services\SealVerifier::class)->payloadFor($interpretation));

            // El estudio pasa a APROBADO (firmado) cuando CADA servicio que lleva reporte tiene su
            // interpretación vigente aprobada: un estudio de tórax + abdomen no se entrega con uno solo.
            // APROBADO es el mismo momento en que entra a la cola de entrega de recepción (pestaña
            // "Para entrega" en /main).
            $study = $interpretation->study->load([
                'studyTypes',
                'interpretations' => fn ($q) => $q->where('kind', '!=', 'practica')->where('is_current', true)->with('studyType'),
            ]);
            $required = $study->reportTypes()->pluck('id');
            $approved = $study->interpretations->where('status', StudyStatus::APROBADO->value)->pluck('study_type_id');

            if ($required->isNotEmpty() && $required->diff($approved)->isEmpty()) {
                $study->update(['status' => StudyStatus::APROBADO]);
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'INTERPRETATION_APPROVED',
                'description' => "Reporte de {$interpretation->studyType?->name} aprobado (versión {$interpretation->version}); firma impresa confirmada.",
                'patient_id' => $study->patient_id,
                'study_id' => $study->id,
                'model_type' => Interpretation::class,
                'model_id' => $interpretation->id,
                'new_values' => ['version' => $interpretation->version, 'signature_ack' => true]
                    + ($doubleReading['required'] ? ['double_reading' => $doubleReading['state'], 'birads' => $doubleReading['final_category']] : []),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            // Matriz 2, renglones 14 y 25: los servicios combinados reciben su versión firmada.
            \App\Domain\Informes\ReportGroups::propagateApproval($interpretation, Auth::user(), $request);
        });

        // Cédula 52: el informe firmado viaja al PACS (PDF encapsulado y SR) si la instalación lo tiene encendido.
        if (\App\Domain\Informes\PacsReportSender::enabled()) {
            \App\Domain\Informes\PacsReportSender::afterResponse($interpretation->id, Auth::id());
        }

        return redirect()->back()->with('success', "Reporte de {$interpretation->studyType?->name} aprobado y firmado.");
    }

    /**
     * Marca que un MÉDICO (radiólogo / maestro / residente) ABRIÓ el estudio en /interpretations:
     * AGENDADO → EN_PROCESO (máquina acordada 2026-06-24). Idempotente y silencioso (devuelve 204);
     * no toca estudios que ya avanzaron ni a usuarios que no son médicos.
     */
    public function open(Request $request, Study $study)
    {
        $doctorRoles = [UserRole::MEDICO, UserRole::DOCTOR_EXTERNO,
            UserRole::RADIOLOGO_MAESTRO, UserRole::RADIOLOGO_RESIDENTE];

        if (in_array(Auth::user()->role, $doctorRoles, true)
            && in_array($study->status, [StudyStatus::AGENDADO, StudyStatus::EN_ESPERA], true)) {
            $study->update(['status' => StudyStatus::EN_PROCESO]);
        }

        return response()->noContent();
    }

    /**
     * Cancela un estudio con motivo (p. ej. el paciente no toleró el estudio). Solo el Administrador
     * (gate cancelar-estudio), como en el sistema anterior. El cobro se CONSERVA (el reembolso, si aplica,
     * lo gestiona admin aparte).
     */
    public function cancel(Request $request, Study $study)
    {
        $validated = $request->validate([
            'cancel_reason' => 'required|string|max:1000',
        ]);

        if (in_array($study->status, [StudyStatus::ENTREGADO, StudyStatus::CANCELADO], true)) {
            return redirect()->back()->withErrors(['error' => 'No se puede cancelar un estudio ya entregado o cancelado.']);
        }

        $study->update([
            'status' => StudyStatus::CANCELADO,
            'cancel_reason' => $validated['cancel_reason'],
            'cancelled_at' => Carbon::now(),
            'cancelled_by' => Auth::id(),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'STUDY_CANCELLED',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'new_values' => ['cancel_reason' => $validated['cancel_reason']],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Estudio cancelado.');
    }

    /**
     * Genera y transmite el PDF de resultados (dompdf) de la versión vigente
     * de la interpretación. Incluye firma + cédula del médico y QR tokenizado.
     */
    public function showPdf(Request $request, $id, InterpretationPdfService $pdfService)
    {
        $interpretation = Interpretation::with(['study.patient', 'studyType'])->findOrFail($id);

        // H-004: los borradores solo los ve quien puede editarlos (InterpretationPolicy::view), y el
        // personal ligado a una sede solo los de su sede (StudyPolicy::viewResults).
        $this->authorize('view', $interpretation);
        $this->authorize('viewResults', $interpretation->study);

        // Variante «carta al médico» (?carta=medico): dirigida al médico que envía.
        $toDoctor = $request->query('carta') === 'medico';
        $pdf = $pdfService->build($interpretation, $toDoctor);

        // Bitácora de acceso a PHI (append-only).
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'INTERPRETATION_PDF_VIEW',
            'patient_id' => $interpretation->study->patient_id,
            'study_id' => $interpretation->study_id,
            'model_type' => Interpretation::class,
            'model_id' => $interpretation->id,
            'new_values' => $toDoctor ? ['carta_medico' => true] : null,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return $pdf->stream($pdfService->filename($interpretation));
    }

    /**
     * PDF combinado del estudio: la interpretación vigente de cada servicio, con su firma. Incluye
     * solo lo que el usuario puede ver (los borradores, solo quien los edita; salen marcados).
     */
    public function showStudyPdf(Request $request, Study $study, InterpretationPdfService $pdfService)
    {
        $this->authorize('viewResults', $study);
        $interpretations = $pdfService->currentFor($study)
            ->filter(fn (Interpretation $i) => Auth::user()->can('view', $i))
            ->values();
        abort_if($interpretations->isEmpty(), 404, 'El estudio no tiene reportes que pueda ver.');

        $toDoctor = $request->query('carta') === 'medico';
        $pdf = $pdfService->buildForStudy($study, $interpretations, $toDoctor);

        // Bitácora de acceso a PHI (append-only).
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'INTERPRETATION_PDF_VIEW',
            'description' => "PDF combinado del estudio #{$study->id} ({$interpretations->count()} servicios)",
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'model_type' => Interpretation::class,
            'new_values' => ['interpretation_ids' => $interpretations->pluck('id')->all(), 'carta_medico' => $toDoctor],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return $pdf->stream($pdfService->filenameForStudy($study));
    }

    /**
     * Envía por correo al paciente el PDF de resultados (PDF adjunto + enlace tokenizado).
     */
    public function sendEmail(Request $request, $id, InterpretationPdfService $pdfService)
    {
        $interpretation = Interpretation::with(['study.patient', 'studyType'])->findOrFail($id);

        $this->authorize('view', $interpretation);
        $this->authorize('viewResults', $interpretation->study);

        $study = $interpretation->study;
        $patient = $study->patient;

        // Solo se entregan reportes aprobados (el borrador no es un resultado oficial).
        if ((int) $interpretation->status !== StudyStatus::APROBADO->value) {
            return redirect()->back()->with('error', 'Solo se pueden enviar reportes aprobados.');
        }

        if (! $patient->email) {
            return redirect()->back()->with('error', 'El paciente no tiene correo electrónico registrado.');
        }

        if (! $study->portalEnabled()) {
            return redirect()->back()->with('error', 'La unidad de este estudio no tiene portal de resultados: el enlace no se puede enviar.');
        }

        // El correo lleva un enlace tokenizado propio (result_tokens, 72 h), como el QR del PDF.
        $portalUrl = ResultToken::issueFor($study, ResultToken::DEFAULT_TTL_HOURS, ResultToken::CHANNEL_EMAIL)->url();

        Mail::to($patient->email)->send(new InterpretationResultMail($interpretation, $portalUrl));

        // Bitácora del envío de PHI (append-only). El detalle va en new_values
        // porque audit_log no tiene columna description (deuda conocida).
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'RESULT_EMAIL_SENT',
            'patient_id' => $patient->id,
            'study_id' => $study->id,
            'model_type' => Interpretation::class,
            'model_id' => $interpretation->id,
            'new_values' => [
                'email' => $patient->email,
                'interpretation_version' => $interpretation->version,
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Resultados enviados a {$patient->email}.");
    }
}
