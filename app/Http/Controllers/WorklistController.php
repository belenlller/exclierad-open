<?php

namespace App\Http\Controllers;

use App\Enums\BranchModule;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\FeeRule;
use App\Models\Patient;
use App\Support\PatientSearch;
use App\Support\Terms;
use App\Support\WorklistCatalogs;
use App\Models\Payer;
use App\Models\PriceList;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\User;
use App\Models\ResultToken;
use App\Mail\InterpretationResultMail;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class WorklistController extends Controller
{
    /**
     * Display the main worklist dashboard.
     *
     * C-1 de la prueba de carga: la lista, los KPI y los puntos se calculan solo si la visita los pide
     * (closures de Inertia), y los catálogos pesados llegan aparte (`heavyCatalogs`, prop diferida y
     * memorizada en App\Support\WorklistCatalogs). Los filtros y búsquedas recargan solo
     * `studies`, `kpis`, `filters` y `loyalty`.
     */
    public function index(Request $request): Response
    {
        $user = Auth::user();

        // 1. Get Filters — scoping por unidad (fuente única): casado a su unidad si no ve todas.
        $branchId = $user->scopedBranch($request->input('branch_id'));

        $filters = [
            'branch_id' => $branchId,
            'start_date' => $request->input('start_date', Carbon::today()->toDateString()),
            'end_date' => $request->input('end_date', Carbon::today()->toDateString()),
            'status' => $request->input('status'),
            'search' => $request->input('search'),
            // Lista por técnico, sala o modalidad, por etapa y por prioridad (cédula 113, 114 y 140).
            'technician_id' => $request->input('technician_id') === 'me' ? 'me' : ($request->integer('technician_id') ?: null),
            'equipment_id' => $request->integer('equipment_id') ?: null,
            'modality_id' => $request->integer('modality_id') ?: null,
            'stage' => \App\Enums\WorkflowStage::tryFrom((string) $request->input('stage'))?->value,
            // Estado de la prueba (matriz 2, renglón 44): solicitado, citado, admitido, comenzado, finalizado, dictado, aprobado.
            'test_state' => \App\Enums\TestState::tryFrom((string) $request->input('test_state'))?->value,
            'priority' => in_array($request->input('priority'), ['normal', 'urgente'], true) ? $request->input('priority') : null,
        ];

        // Quien no cobra (el técnico, como en el sistema anterior) no recibe dinero: ni precios ni
        // honorarios del estudio, ni pagos, facturas, totales del día o saldos de puntos. Tampoco en
        // una unidad activa sin caja (BX-18).
        $showMoney = $user->seesMoneyIn($branchId);

        // La lista, los KPI y los saldos de puntos salen de la misma consulta: se arma una sola vez.
        $worklist = null;
        $data = function () use (&$worklist, $request, $user, $filters, $showMoney) {
            return $worklist ??= $this->worklistData($request, $user, $filters, $showMoney);
        };

        return Inertia::render('Worklist', [
            'loyalty' => fn () => $data()['loyalty'],
            'studies' => fn () => $data()['studies'],
            'filters' => $filters,
            'kpis' => fn () => $data()['kpis'],
            'showMoney' => $showMoney,
            // Columnas, orden y filtros guardados de esta persona (cédula 114, 118, 135 y 137).
            'listPrefs' => \App\Http\Controllers\ListPreferenceController::forUser($user, 'worklist'),
            // Centro de hemodiálisis: sin portal de pacientes, sobre ni CD; se imprime la nota (BM-20).
            'hemodialysis' => \App\Support\Hemodialysis::enabled(),
            // 4. Retrieve Catalog data for drawer and filters
            'catalogs' => fn () => [
                'branches' => Branch::visibleTo($user)->active()->ordered()->get(),
                'payers' => Payer::where('active', true)->get(),
                // Asignación de recepción (paridad v1: técnico y médico que interpreta)
                'technicians' => User::where('role', UserRole::TECNICO)->where('active', true)->get(['id', 'name']),
                'radiologists' => User::where('role', UserRole::MEDICO)->where('active', true)->get(['id', 'name']),
                'statuses' => collect(StudyStatus::cases())->map(fn ($s) => [
                    'value' => $s->value,
                    'label' => $s->label(),
                ]),
                // Flujo RIS: etapas, salas y modalidades para filtrar y para el panel «Sala».
                'stages' => \App\Enums\WorkflowStage::options(),
                'testStates' => \App\Enums\TestState::options(),
                'myTestSteps' => array_map(fn ($s) => $s->value, \App\Enums\TestState::stepsFor($user->role)),
                'rooms' => \App\Models\Equipment::active()
                    ->whereIn('branch_id', Branch::visibleTo($user)->pluck('id'))
                    ->orderBy('branch_id')->orderBy('sort_order')->get(['id', 'name', 'code', 'branch_id', 'modality_id']),
                'modalities' => \App\Models\Modality::orderBy('code')->get(['id', 'code', 'name']),
                // Motivos de descuento (catálogo) para el selector del POS.
                'discountReasons' => \App\Models\DiscountReason::where('active', true)
                    ->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
                // Formas de pago del v1 (PaymentMethod) + bancos (catálogo v1) para el POS.
                // Catálogo (nombre visible, oculta, clase); `selectable` decide el selector del POS.
                'paymentMethods' => app(\App\Domain\Billing\PaymentMethodCatalog::class)->options(),
                'banks' => [
                    'BANORTE', 'BBVA BANCOMER', 'BANAMEX', 'SANTANDER', 'HSBC', 'SCOTIABANK',
                    'BANBAJÍO', 'INBURSA', 'BANREGIO', 'BANCO AZTECA', 'BANCOPPEL', 'OTRO',
                ],
            ],
            // 5. Catálogos pesados, después de pintar la lista (C-1): servicios que se ofrecen en la unidad
            // activa (todas si no tiene catálogo restringido), médicos que envían y, para quien ve dinero,
            // el precio de cada servicio por convenio (el drawer muestra el costo al cambiar de convenio).
            'heavyCatalogs' => Inertia::defer(fn () => [
                'studyTypes' => WorklistCatalogs::studyTypes($branchId),
                'doctors' => WorklistCatalogs::doctors(),
                'pricingMatrix' => $showMoney ? WorklistCatalogs::pricingMatrix() : [],
            ]),
        ]);
    }

    /**
     * Estudios de la lista con sus filtros, los KPI del día y los saldos de puntos de cliente frecuente.
     *
     * @param  array{branch_id: ?int, start_date: ?string, end_date: ?string, status: ?string, search: ?string}  $filters
     * @return array{studies: \Illuminate\Support\Collection, kpis: array, loyalty: array}
     */
    private function worklistData(Request $request, User $user, array $filters, bool $showMoney): array
    {
        $branchId = $filters['branch_id'];
        $startDate = $filters['start_date'];
        $endDate = $filters['end_date'];
        $status = $filters['status'];
        $search = $filters['search'];

        // Búsqueda desacoplada de la fecha: si el usuario busca por nombre y NO fijó
        // fechas, se busca en todo el histórico (antes "Judy" devolvía vacío por el
        // default a hoy). Sin búsqueda, sí se aplica el rango (operación diaria).
        $hasExplicitDates = $request->filled('start_date') || $request->filled('end_date');
        $applyDateFilter = ! $search || $hasExplicitDates;

        // 2. Query Studies
        $studiesQuery = Study::with([
            'patient',
            'branch',
            'payer',
            'doctor',
            'technician:id,name',
            'radiologist:id,name',
            'studyTypes',
            'costs.studyType',
            // «Recaudó»: nombre del cajero; serializado, `collected_by` pasa del id a {id, name} (BM-15).
            'payments.collectedBy:id,name',
            'invoices:id,type,status,uuid,folio', // indicador facturado/no + tipo (CFDI)
            // Caja (feat/caja): órdenes de solicitud adjuntas (tab Solicitud).
            'requestFiles:id,study_id,title,mime,size,created_at',
            // Flujo RIS: sala, modalidad e indicadores de imágenes (StudyIndicators).
            'equipment:id,name,code',
            ...array_slice(\App\Support\StudyIndicators::EAGER, 1),
        ]);

        if ($branchId) {
            $studiesQuery->where('branch_id', $branchId);
        }

        if ($applyDateFilter && $startDate) {
            \App\Support\DayRange::from($studiesQuery, 'study_date', $startDate);
        }
        if ($applyDateFilter && $endDate) {
            \App\Support\DayRange::until($studiesQuery, 'study_date', $endDate);
        }

        if ($status) {
            $studiesQuery->where('status', $status);
        }

        if ($tech = $filters['technician_id'] ?? null) {
            $studiesQuery->where('technician_id', $tech === 'me' ? $user->id : $tech);
        }
        if ($room = $filters['equipment_id'] ?? null) {
            $studiesQuery->where('equipment_id', $room);
        }
        if ($modality = $filters['modality_id'] ?? null) {
            $studiesQuery->where(fn ($q) => $q->whereHas('studyTypes', fn ($t) => $t->where('modality_id', $modality))
                ->orWhereHas('equipment', fn ($e) => $e->where('modality_id', $modality)));
        }
        if ($stage = \App\Enums\WorkflowStage::tryFrom((string) ($filters['stage'] ?? ''))) {
            \App\Enums\WorkflowStage::constrain($studiesQuery, $stage);
        }
        if ($testState = \App\Enums\TestState::tryFrom((string) ($filters['test_state'] ?? ''))) {
            \App\Enums\TestState::constrain($studiesQuery, $testState);
        }
        if ($priority = $filters['priority'] ?? null) {
            $studiesQuery->where('priority', $priority);
        }

        // Matriz 2, renglones 13 y 41: uno o varios números de paciente («1024, 2048») o el folio del estudio
        // («EST-55», código de barras de la etiqueta) traen esos estudios.
        $numeric = $search ? \App\Domain\Matriz2\StudySearchTerms::parse($search) : null;
        if ($numeric !== null) {
            \App\Domain\Matriz2\StudySearchTerms::apply($studiesQuery, $numeric);
        } elseif ($search) {
            $studiesQuery->where(function ($q) use ($search) {
                // Nombre en cualquier orden y sin acentos (BM-01).
                $q->whereHas('patient', fn ($pq) => $pq->buscar($search, [...PatientSearch::NAME_COLUMNS, 'email']))->orWhere('notes', 'like', "%{$search}%")
                  ->orWhere('placeholder_reason', 'like', "%{$search}%")
                  // Matriz 2, renglón 57: también por el titular del seguro o su credencial.
                  ->orWhereIn('patient_id', \App\Models\PatientCoverage::matching($search, 50)->pluck('patient_id'));
            });
        }

        // Fetch paginated or complete results (let's get latest first)
        $studies = $studiesQuery->orderBy('study_date', 'desc')->get();

        // Lo registrado o cobrado solo lo modifica el Administrador (la pantalla bloquea esos campos).
        $studies->each(fn (Study $study) => $study->setAttribute('reception_locked', self::lockedForReception($study)));
        // Etapa, imágenes y banderas por fila (cédula 80, 132, 134 y 140).
        \App\Support\StudyIndicators::apply($studies);

        // 3. Calculate Server-Side KPIs (Today's statistics)
        $todayStart = Carbon::today();
        $todayEnd = Carbon::today()->endOfDay();

        $todayQuery = Study::whereBetween('study_date', [$todayStart, $todayEnd]);
        if ($branchId) {
            $todayQuery->where('branch_id', $branchId);
        }

        // Solo el número: contar en la base, sin traer los modelos.
        $todayCount = $todayQuery->count();

        // Cash collection today (from payments registered today)
        $todayPaymentsQuery = \App\Models\Payment::active()->whereBetween('created_at', [$todayStart, $todayEnd]);
        if ($branchId) {
            $todayPaymentsQuery->where('branch_id', $branchId);
        }
        $todayCollection = (float) $todayPaymentsQuery->sum('total');

        // Unpaid counts and totals
        $pendingPaymentsCount = 0;
        $pendingPaymentsTotal = 0.0;

        // Un estudio cancelado no es pendiente de cobro (PV-02).
        foreach ($studies as $std) {
            if ($std->status !== StudyStatus::CANCELADO && ! $std->isPaid()) {
                $pendingPaymentsCount++;
                $pendingPaymentsTotal += $std->totalPrice();
            }
        }

        if (! $showMoney) {
            $studies->each(function (Study $study) {
                $study->setRelation('payments', collect())->setRelation('invoices', collect());
                $study->costs->each->makeHidden(['price', 'doctor_fee', 'technician_fee', 'material_cost']);
            });
        }

        // Caja (feat/caja): tarjeta de cliente frecuente — saldo por paciente de Público en General
        // (el POS muestra el recuadro de puntos; la autoridad del canje es PaymentController).
        $loyaltyService = app(\App\Domain\Loyalty\Services\LoyaltyService::class);
        // Programa apagado en la instancia (BM-07): sin convenio elegible, el POS no muestra puntos ni pide confirmación.
        $publicPayerId = $loyaltyService::enabled() ? $loyaltyService->publicPayer()?->id : null;
        $loyalty = [
            'public_payer_id' => $publicPayerId,
            'balances' => $showMoney ? $loyaltyService->balancesFor(
                $studies->where('payer_id', $publicPayerId)->pluck('patient_id')->unique()->values()->all()
            ) : [],
        ];

        return [
            'studies' => $studies,
            'kpis' => [
                'today_count' => $todayCount,
                'today_collection' => $showMoney ? $todayCollection : null,
                'pending_count' => $showMoney ? $pendingPaymentsCount : null,
                'pending_total' => $showMoney ? $pendingPaymentsTotal : null,
            ],
            'loyalty' => $loyalty,
        ];
    }

    /**
     * GET /patients/autocomplete: el buscador de las pantallas que agendan o registran (Agenda y su alta por lotes,
     * Lista de trabajo, Hemodiálisis y AgendaQX). Pide el permiso de esas pantallas y devuelve, además de nombre,
     * edad y nacimiento, el teléfono y el domicilio que leen al elegir al paciente (revisión del 23-nov, hallazgo 5).
     * Los pacientes son de todas las unidades (D-16).
     */
    public function autocompletePatientsToSchedule(Request $request)
    {
        abort_unless(self::schedulesPatients($request->user()), 403);

        return $this->patientMatches($request, true);
    }

    /**
     * GET /interpretations/patients/search: el filtro de paciente de Procedimientos y de Importar estudios
     * (can:consultar-interpretaciones; también las cuentas externas, acotadas abajo). Sin datos de contacto.
     */
    public function autocompletePatients(Request $request)
    {
        return $this->patientMatches($request, false);
    }

    /**
     * ¿Usa el buscador de /patients/autocomplete? Quien agenda o registra (operar-agenda, operar-worklist,
     * agendar-hemodialisis) y, con Quirófanos encendido, quien ve AgendaQX, donde el cirujano agenda.
     */
    private static function schedulesPatients(User $user): bool
    {
        $gate = \Illuminate\Support\Facades\Gate::forUser($user);

        return $gate->any(['operar-agenda', 'operar-worklist', 'agendar-hemodialisis'])
            || ((bool) \App\Models\Setting::get('quirofano_enabled', false) && $gate->allows('ver-agenda-qx'));
    }

    /**
     * Pacientes que coinciden con `q`. Solo lo que leen las pantallas que buscan (minimización): sin correo,
     * segundo teléfono, estado, municipio, estado civil ni ocupación; teléfono y domicilio solo con `$contact`.
     */
    private function patientMatches(Request $request, bool $contact)
    {
        $search = $request->input('q');
        if (strlen($search) < 2) {
            return response()->json([]);
        }

        // Búsqueda vía Scout (Meilisearch o database engine según SCOUT_DRIVER);
        // withCount añade la cantidad de estudios.
        // Sin alias (expedientes unificados en otro). Si escriben el número de un alias ("#123"),
        // se ofrece el expediente vigente al que se unificó.
        $found = Patient::searchUsesScout()
            ? Patient::search($search)
                ->query(fn ($q) => $q->vigentes()->withCount('studies'))
                ->take(10)
                ->get()
            : Patient::vigentes()->buscar($search, PatientSearch::ALL_COLUMNS)->withCount('studies')
                ->orderBy('paternal_last_name')
                ->orderBy('first_name')
                ->limit(10)
                ->get();
        if (preg_match('/^#?\s*(\d{1,10})$/', trim($search), $m)
            && ($currentId = Patient::currentIdFor((int) $m[1])) !== (int) $m[1]) {
            $current = Patient::withCount('studies')->find($currentId);
            $found = $found->reject(fn ($p) => $p->is($current))->prepend($current);
        }

        // Cuentas externas (MF-04): solo pacientes con estudios de su convenio, con el conteo de ESOS
        // estudios y sin datos de contacto.
        $user = Auth::user();
        if (\App\Support\AccountScope::restricted($user)) {
            $counts = \App\Support\AccountScope::apply(\App\Models\Study::query(), $user)
                ->whereIn('patient_id', $found->filter()->pluck('id'))
                ->selectRaw('patient_id, COUNT(*) as total')->groupBy('patient_id')
                ->pluck('total', 'patient_id');

            return response()->json($found->filter(fn ($p) => $p && isset($counts[$p->id]))->values()
                ->map(fn ($patient) => [
                    'id' => $patient->id,
                    'first_name' => $patient->first_name,
                    'paternal_last_name' => $patient->paternal_last_name,
                    'maternal_last_name' => $patient->maternal_last_name,
                    'full_name' => $patient->fullName,
                    'birth_date' => $patient->birth_date?->toDateString(),
                    'age' => $patient->age,
                    'studies_count' => (int) $counts[$patient->id],
                    'label' => "{$patient->fullName} · {$patient->age} años · "
                        .($patient->birth_date ? $patient->birth_date->format('d/m/Y') : 's/f')
                        ." · {$counts[$patient->id]} estudios",
                ]));
        }

        // Matriz 2, renglón 57: también pacientes cuyo titular del seguro o credencial coincide; la etiqueta dice
        // quién es el titular.
        $holders = [];
        foreach (\App\Models\PatientCoverage::matching($search, 10) as $coverage) {
            $p = $coverage->patient ? Patient::withCount('studies')->find(Patient::currentIdFor($coverage->patient_id)) : null;
            if ($p === null) {
                continue;
            }
            $holders[$p->id] = 'titular: '.$coverage->holderLabel().($coverage->member_number ? ' · credencial '.$coverage->member_number : '');
            if (! $found->contains(fn ($f) => $f?->id === $p->id)) {
                $found->push($p);
            }
        }

        $patients = $found->filter()->values()
            ->map(function ($patient) use ($holders, $contact) {
                return [
                    'id' => $patient->id,
                    'first_name' => $patient->first_name,
                    'paternal_last_name' => $patient->paternal_last_name,
                    'maternal_last_name' => $patient->maternal_last_name,
                    'full_name' => $patient->fullName,
                    'gender' => $patient->gender,
                    'birth_date' => $patient->birth_date ? $patient->birth_date->toDateString() : null,
                    'age' => $patient->age,
                    'studies_count' => $patient->studies_count,
                ] + ($contact ? [
                    // Agenda y AgendaQX muestran el teléfono; la Lista de trabajo, teléfono y domicilio.
                    'phone_primary' => $patient->phone_primary,
                    'address' => $patient->address,
                ] : []) + [
                    // Etiqueta enriquecida: nombre · edad · nacimiento · # estudios
                    'label' => "{$patient->fullName} · {$patient->age} años · "
                        . ($patient->birth_date ? $patient->birth_date->format('d/m/Y') : 's/f')
                        . " · {$patient->studies_count} estudios"
                        . (isset($holders[$patient->id]) ? ' · '.$holders[$patient->id] : ''),
                    'holder' => $holders[$patient->id] ?? null,
                ];
            });

        return response()->json($patients);
    }

    /**
     * Autocomplete doctors search.
     */
    public function autocompleteDoctors(Request $request)
    {
        $search = $request->input('q');
        if (strlen($search) < 2) {
            return response()->json([]);
        }

        $doctors = Doctor::active()
            ->where('name', 'like', "%{$search}%")
            ->orWhere('specialty', 'like', "%{$search}%")
            ->limit(10)
            ->get()
            ->map(function ($doc) {
                return [
                    'id' => $doc->id,
                    'name' => $doc->name,
                    'label' => "{$doc->name} ({$doc->specialty})",
                ];
            });

        return response()->json($doctors);
    }

    /**
     * Create a new Study and Patient if necessary.
     */
    public function store(Request $request)
    {
        // Urgencias (cédula 100): paciente no identificado. Sin nombre ni teléfono; con edad estimada. Nace con
        // un expediente temporal que después se concilia con la unificación de expedientes.
        $unidentified = ! $request->filled('patient_id') && $request->boolean('unidentified');
        $newPatient = $request->filled('patient_id') || $unidentified ? 'nullable' : 'required';
        $validated = $request->validate([
            // Patient details
            'patient_id' => 'nullable|exists:patients,id',
            'unidentified' => 'sometimes|boolean',
            'estimated_age' => ($unidentified ? 'required' : 'nullable').'|integer|min:0|max:120',
            'first_name' => "{$newPatient}|nullable|string|max:255",
            'paternal_last_name' => "{$newPatient}|nullable|string|max:255",
            'maternal_last_name' => 'nullable|string|max:255',
            'gender' => "{$newPatient}|nullable|string|in:M,F".($unidentified ? ',Otro' : ''),
            'birth_date' => "{$newPatient}|nullable|date",
            'phone_primary' => "{$newPatient}|nullable|string",
            'phone_secondary' => 'nullable|string',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string',
            'state' => 'nullable|string',
            'municipality' => 'nullable|string',
            'civil_status' => 'nullable|string',
            'occupation' => 'nullable|string',

            // Study details
            'branch_id' => ['required', Rule::exists('branches', 'id')->where('active', true)],
            'payer_id' => 'required|exists:payers,id',
            'doctor_id' => 'nullable|exists:doctors,id',
            'doctor_name' => 'nullable|string|max:255', // If doctor is not in db, auto-create
            'study_type_ids' => 'required|array|min:1',
            'study_type_ids.*' => 'exists:study_types,id',
            'placeholder_reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
            'priority' => ['nullable', Rule::in(['normal', 'urgente'])],
        ]);
        // Solo en una unidad donde la persona puede actuar (no se confía en el branch_id del formulario).
        $this->ensureBranch($validated['branch_id']);
        $this->ensureBranchModule($validated['branch_id'], BranchModule::WORKLIST);
        if ($missing = Branch::find($validated['branch_id'])->notOffered($validated['study_type_ids'])) {
            return redirect()->back()->withErrors(['study_type_ids' => AgendaController::notOfferedMessage($validated['branch_id'], $missing)]);
        }

        DB::beginTransaction();

        try {
            // 1. Resolve or Create Patient
            if ($validated['patient_id'] ?? null) {
                $patient = Patient::findOrFail($validated['patient_id']);
            } elseif ($unidentified) {
                $patient = \App\Domain\Workflow\UnidentifiedPatient::create(
                    (int) $validated['estimated_age'], $validated['gender'] ?? null, $request);
            } else {
                $patient = Patient::create([
                    'first_name' => $validated['first_name'],
                    'paternal_last_name' => $validated['paternal_last_name'],
                    'maternal_last_name' => $validated['maternal_last_name'] ?? null,
                    'gender' => $validated['gender'],
                    'birth_date' => $validated['birth_date'],
                    'phone_primary' => $validated['phone_primary'],
                    'phone_secondary' => $validated['phone_secondary'] ?? null,
                    'email' => $validated['email'] ?? null,
                    'address' => $validated['address'] ?? null,
                    'state' => $validated['state'] ?? null,
                    'municipality' => $validated['municipality'] ?? null,
                    'civil_status' => $validated['civil_status'] ?? null,
                    'occupation' => $validated['occupation'] ?? null,
                ]);

                AuditLog::create([
                    'user_id' => Auth::id(),
                    'action' => 'PATIENT_CREATE',
                    'patient_id' => $patient->id,
                    'description' => "Paciente creado: {$patient->fullName}",
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            }

            // 2. Resolve Doctor (or create if doctor_name is provided)
            $doctorId = $validated['doctor_id'] ?? null;
            if (!$doctorId && !empty($validated['doctor_name'])) {
                $doctor = Doctor::create([
                    'name' => $validated['doctor_name'],
                    'specialty' => 'General / Desconocido',
                    'active' => true,
                ]);
                $doctorId = $doctor->id;

                AuditLog::create([
                    'user_id' => Auth::id(),
                    'action' => 'DOCTOR_CREATE',
                    'description' => "Doctor auto-creado desde registro de estudio: {$doctor->name}",
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            }

            // 3. Create Study
            $study = Study::create([
                'patient_id' => $patient->id,
                'branch_id' => $validated['branch_id'],
                'payer_id' => $validated['payer_id'],
                'doctor_id' => $doctorId,
                'study_date' => Carbon::now(),
                // Crear un estudio en recepción = REGISTRO DE RECEPCIÓN (paciente presente) → EN_PROCESO,
                // con lo que entra a la estación médica (/interpretations). Las citas de Agenda nacen
                // AGENDADO y solo aparecen para los médicos cuando recepción las registra (ver update()).
                'status' => StudyStatus::EN_PROCESO,
                'placeholder_reason' => $validated['placeholder_reason'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'priority' => $validated['priority'] ?? ($unidentified ? 'urgente' : 'normal'),
            ]);
            if (filled($validated['notes'] ?? null)) {
                \App\Models\StudyNote::create(['study_id' => $study->id, 'user_id' => Auth::id(), 'stage' => 'admision', 'body' => trim($validated['notes'])]);
            }

            // 4. Attach study types and calculate costs server-side
            $study->studyTypes()->attach($validated['study_type_ids']);
            $this->buildStudyCosts($study, $validated['study_type_ids'], (int) $validated['payer_id']);

            // Create Audit Log
            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'STUDY_CREATE',
                'patient_id' => $patient->id,
                'study_id' => $study->id,
                'description' => "Estudio registrado exitosamente. Folio/ID: {$study->id} para paciente: {$patient->fullName}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            // Registro directo = admisión (cédula 80 y 96): hora de llegada y aviso a la MWL (StudyAdmitted).
            app(\App\Domain\Workflow\ExamProgress::class)->admit($study, $request->user());

            DB::commit();

            return redirect()->back()->with('success', Terms::text('worklist.registro_ok', 'Estudio registrado correctamente.'));

        } catch (\Exception $e) {
            DB::rollBack();
            // El detalle va al log, no a la pantalla (puede traer SQL o rutas del servidor).
            report($e);

            return redirect()->back()->withErrors(['error' => Terms::text('worklist.registro_error', 'No se pudo registrar el estudio. Inténtalo de nuevo.')]);
        }
    }

    /**
     * GUARDAR de recepción.
     * Verifica/asigna datos del estudio y marca al paciente "en el edificio":
     * AGENDADO (8) → EN_PROCESO (1). Mejora sobre el v1 (que ponía 1 SIEMPRE):
     * no regresa estudios que ya avanzaron en el ciclo (9/10/3/4).
     */
    public function update(Request $request, int $id)
    {
        $study = Study::with(['studyTypes', 'payments'])->findOrFail($id);
        $this->ensureBranch($study->branch_id, 404);

        $validated = $request->validate([
            'patient_id' => 'required|exists:patients,id',
            'payer_id' => 'required|exists:payers,id',
            'doctor_id' => 'nullable|exists:doctors,id',
            'technician_id' => 'nullable|exists:users,id',
            'radiologist_id' => 'nullable|exists:users,id',
            'study_date' => 'required|date',
            'study_type_ids' => 'required|array|min:1',
            'study_type_ids.*' => 'exists:study_types,id',
            'notes' => 'nullable|string',
        ]);

        // Paridad con el sistema anterior: lo ya registrado o cobrado solo lo modifica el Administrador;
        // los demás, sobre un estudio así, solo cambian el técnico y el radiólogo asignados.
        if (self::lockedForReception($study) && $request->user()->cannot('editar-estudio-registrado')
            && ($changed = $this->changedRegisteredFields($study, $validated)) !== []) {
            return redirect()->back()->withErrors(['error' => Terms::text('worklist.el_estudio_inicio', 'El estudio')
                .' ya está '.Terms::text('worklist.registrado_cobrado', 'registrado o cobrado').': solo el Administrador cambia '.implode(', ', $changed).'. Puedes cambiar '
                .Terms::text('worklist.asignables_srv', 'el técnico y el radiólogo asignados').'.']);
        }

        DB::beginTransaction();

        try {
            $statusBefore = $study->status;
            $notesBefore = trim((string) $study->notes);

            $study->update([
                'patient_id' => $validated['patient_id'],
                'payer_id' => $validated['payer_id'],
                'doctor_id' => $validated['doctor_id'],
                'technician_id' => $validated['technician_id'],
                'radiologist_id' => $validated['radiologist_id'],
                'study_date' => Carbon::parse($validated['study_date']),
                'notes' => $validated['notes'] ?? null,
            ]);

            // Sincronizar estudios solicitados + recalcular costos server-side si cambió algo.
            $newTypeIds = collect($validated['study_type_ids'])->map(fn ($v) => (int) $v)->sort()->values();
            $currentTypeIds = $study->studyTypes->pluck('id')->sort()->values();
            $payerChanged = (int) $study->getOriginal('payer_id') !== (int) $validated['payer_id'];

            if ($newTypeIds->all() !== $currentTypeIds->all() || $payerChanged) {
                $study->studyTypes()->sync($newTypeIds);
                $study->costs()->delete();
                $this->buildStudyCosts($study, $newTypeIds->all(), (int) $validated['payer_id']);
            }

            // REGISTRO DE RECEPCIÓN: al guardar una cita AGENDADA (el paciente llegó), el estudio pasa
            // a EN_PROCESO y recién entonces aparece en la estación médica (/interpretations). Los
            // médicos NO ven Agendados (decisión de producto 2026-06-25).
            if ($statusBefore === StudyStatus::AGENDADO) {
                // Notas por etapa (cédula 116): la nota de la cita se conserva y la de admisión va aparte.
                $this->keepStageNotes($study, $notesBefore, trim((string) ($validated['notes'] ?? '')));
                app(\App\Domain\Workflow\ExamProgress::class)->admit($study, $request->user());
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'STUDY_RECEPTION_SAVE',
                'patient_id' => $study->patient_id,
                'study_id' => $study->id,
                'description' => $statusBefore === StudyStatus::AGENDADO
                    ? "Recepción confirmó llegada del paciente (Agendado → En proceso), estudio #{$study->id}"
                    : "Recepción actualizó datos del estudio #{$study->id}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            DB::commit();

            return redirect()->back()->with('success', $statusBefore === StudyStatus::AGENDADO
                ? 'Paciente recibido: '.Terms::text('worklist.el_estudio', 'el estudio').' pasó a "En proceso".'
                : Terms::text('worklist.actualizado_ok', 'Estudio actualizado correctamente.'));
        } catch (\Exception $e) {
            DB::rollBack();
            report($e);

            return redirect()->back()->withErrors(['error' => Terms::text('worklist.guardar_error', 'No se pudo guardar el estudio. Inténtalo de nuevo.')]);
        }
    }

    /**
     * Al admitir una cita, la nota de la cita queda como nota «cita» (si aún no lo estaba) y lo que recepción
     * agregó queda como nota «admisión». El campo `notes` sigue guardando el texto completo, como antes.
     */
    private function keepStageNotes(Study $study, string $before, string $after): void
    {
        if ($before !== '' && ! \App\Models\StudyNote::where('study_id', $study->id)->where('stage', 'cita')->exists()) {
            \App\Models\StudyNote::create(['study_id' => $study->id, 'user_id' => null, 'stage' => 'cita', 'body' => $before]);
        }
        $added = $before !== '' && str_starts_with($after, $before) ? trim(substr($after, strlen($before))) : $after;
        if ($after !== $before && $added !== '') {
            \App\Models\StudyNote::create(['study_id' => $study->id, 'user_id' => Auth::id(), 'stage' => 'admision', 'body' => $added]);
        }
    }

    /** ¿El estudio ya pasó de cita a registro, o ya tiene cobro vigente? Entonces Recepción no lo modifica. */
    public static function lockedForReception(Study $study): bool
    {
        return $study->status !== StudyStatus::AGENDADO
            || $study->payments->contains(fn ($p) => $p->cancelled_at === null);
    }

    /** @return list<string> datos del estudio registrado que la petición cambiaría (fuera de las asignaciones) */
    private function changedRegisteredFields(Study $study, array $validated): array
    {
        $changed = [];
        if ((int) $validated['patient_id'] !== (int) $study->patient_id) {
            $changed[] = 'el paciente';
        }
        if ((int) $validated['payer_id'] !== (int) $study->payer_id) {
            $changed[] = 'el convenio';
        }
        if ((int) ($validated['doctor_id'] ?? 0) !== (int) $study->doctor_id) {
            $changed[] = 'el '.Terms::text('worklist.doctor_envia_min', 'médico que envía');
        }
        if (Carbon::parse($validated['study_date'])->format('Y-m-d H:i') !== $study->study_date->format('Y-m-d H:i')) {
            $changed[] = 'la fecha';
        }
        $requested = collect($validated['study_type_ids'])->map(fn ($v) => (int) $v)->unique()->sort()->values()->all();
        if ($requested !== $study->studyTypes->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all()) {
            $changed[] = 'los servicios';
        }
        if (trim((string) ($validated['notes'] ?? '')) !== trim((string) $study->notes)) {
            $changed[] = 'las notas';
        }

        return $changed;
    }

    /**
     * Entrega de resultados:
     * APROBADO (11) o RETRASO (5) → ENTREGADO (4) capturando a quién se entrega.
     * (Máquina acordada 2026-06-24: el estudio aprobado/firmado es lo que se entrega; "Para entrega"
     * es la pestaña de recepción sobre los APROBADOS sin entregar.)
     */
    public function deliver(Request $request, int $id)
    {
        $validated = $request->validate([
            'delivered_to' => 'required|string|max:255',
            'channel' => 'nullable|in:persona,email,whatsapp', // canal de entrega
            // PA-08: por correo, al paciente (por omisión) y/o al médico que envía.
            'notify_patient' => 'sometimes|boolean',
            'notify_doctor' => 'sometimes|boolean',
        ]);

        $study = Study::with(['patient', 'doctor'])->findOrFail($id);
        $this->ensureBranch($study->branch_id, 404);

        // Aprobado/Retraso = primera entrega; Entregado = RE-ENVÍO manual (recepción reenvía la
        // interpretación firmada por correo/WhatsApp). No se permite entregar sin firma.
        if (! in_array($study->status, [StudyStatus::APROBADO, StudyStatus::RETRASO, StudyStatus::ENTREGADO], true)) {
            return redirect()->back()->withErrors([
                'error' => 'Solo se pueden enviar resultados de estudios aprobados (firmados).',
            ]);
        }
        // Biopsias: en cualquier canal (en persona incluida), solo con nota finalizada y correlación firmada
        // sobre el resultado vigente: la misma condición que correo, WhatsApp y portal (BiopsyResultPdfService).
        if ($blocked = app(\App\Services\BiopsyResultPdfService::class)->deliveryBlockReason($study)) {
            return redirect()->back()->withErrors(['error' => $blocked]);
        }

        // Entrega por CORREO: al paciente, el PDF con su enlace tokenizado (result_tokens, 72 h); al médico que
        // envía (PA-08, paridad con el viejo), la «carta al médico» sin el enlace, que es personal del paciente.
        if (($validated['channel'] ?? null) === 'email') {
            $toPatient = (bool) ($validated['notify_patient'] ?? true);
            $toDoctor = (bool) ($validated['notify_doctor'] ?? false);
            $interp = $study->interpretations()->where('status', 11)->where('is_current', true)
                ->latest('id')->first();
            // Biopsias: sin interpretación, un estudio intervencionista con correlación firmada envía su resultado.
            $biopsy = ! $interp && app(\App\Services\BiopsyResultPdfService::class)->isReady($study);
            if (! $interp && ! $biopsy) {
                return redirect()->back()->withErrors(['error' => 'No hay reporte aprobado que enviar.']);
            }
            if (! $toPatient && ! $toDoctor) {
                return redirect()->back()->withErrors(['error' => 'Elige a quién enviar el correo.']);
            }
            if ($toPatient && ! $study->portalEnabled()) {
                return redirect()->back()->withErrors(['error' => 'La unidad de este estudio no tiene portal de resultados: el enlace no se puede enviar.']);
            }
            if ($toPatient && ! $study->patient->email) {
                return redirect()->back()->withErrors(['error' => 'El paciente no tiene correo registrado.']);
            }
            $doctorEmail = trim((string) $study->doctor?->email);
            if ($toDoctor && ($biopsy || $doctorEmail === '')) {
                return redirect()->back()->withErrors(['error' => $biopsy
                    ? 'El resultado de biopsia se envía solo al paciente.'
                    : 'El médico que envía no tiene correo registrado.']);
            }

            $sent = [];
            if ($toPatient) {
                $portalUrl = ResultToken::issueFor($study, ResultToken::DEFAULT_TTL_HOURS, ResultToken::CHANNEL_EMAIL)->url();
                Mail::to($study->patient->email)->send($biopsy
                    ? new \App\Mail\BiopsyResultMail($study, $portalUrl)
                    : new InterpretationResultMail($interp, $portalUrl));
                $sent['paciente'] = $study->patient->email;
            }
            if ($toDoctor) {
                Mail::to($doctorEmail)->send(new InterpretationResultMail($interp, null, toDoctor: true));
                $sent['medico'] = $doctorEmail;
            }
            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'RESULT_EMAIL_SENT',
                'patient_id' => $study->patient_id,
                'study_id' => $study->id,
                'new_values' => $sent,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        $study->update([
            'status' => StudyStatus::ENTREGADO,
            'delivered_to' => $validated['delivered_to'],
            'delivered_at' => Carbon::now(),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'STUDY_DELIVER',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Resultados del estudio #{$study->id} entregados a: {$validated['delivered_to']}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Entrega registrada correctamente.');
    }

    /**
     * Devuelve el enlace tokenizado de resultados (para compartir por WhatsApp desde la entrega de
     * recepción) + el correo/teléfono del paciente. Solo si hay reporte aprobado. JSON.
     */
    public function resultLink(Request $request, int $id)
    {
        $study = Study::with('patient')->findOrFail($id);
        $this->ensureBranch($study->branch_id, 404);
        $interp = $study->interpretations()->where('status', 11)->where('is_current', true)
            ->latest('id')->first();
        // Biopsias: el resultado de biopsia firmado también se comparte por el portal.
        if (! $interp && ! app(\App\Services\BiopsyResultPdfService::class)->isReady($study)) {
            return response()->json(['error' => 'El estudio no tiene un reporte aprobado.'], 422);
        }
        if (! $study->portalEnabled()) {
            return response()->json(['error' => 'La unidad de este estudio no tiene portal de resultados: el enlace no se puede enviar.'], 422);
        }
        $token = ResultToken::issueFor($study, ResultToken::DEFAULT_TTL_HOURS, ResultToken::CHANNEL_WHATSAPP);

        return response()->json([
            'url' => $token->url(),
            'patient_email' => $study->patient->email,
            'patient_phone' => $study->patient->phone_primary ?: $study->patient->phone_secondary,
        ]);
    }

    /**
     * Costos por estudio (precio por dependencia + honorarios por reglas de datos).
     * Server-side SIEMPRE; usado por store() y update().
     */
    private function buildStudyCosts(Study $study, array $studyTypeIds, int $payerId): void
    {
        app(\App\Services\StudyCostService::class)->build($study, $studyTypeIds, $payerId);
    }
}
