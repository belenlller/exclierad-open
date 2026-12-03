<?php

namespace App\Http\Controllers;

use App\Domain\Agenda\AgendaSlotGuard;
use App\Enums\BranchModule;
use App\Enums\StudyStatus;
use App\Models\AgendaBlock;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\Equipment;
use App\Models\FeeRule;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\PriceList;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AgendaController extends Controller
{
    /**
     * Display the agenda/calendar dashboard.
     */
    public function index(Request $request): Response
    {
        // Sin alias (expedientes unificados en otro).
        $patients = Patient::vigentes()->orderBy('created_at', 'desc')
            ->limit(50)
            ->get()
            ->map(function ($patient) {
                return [
                    'id' => $patient->id,
                    'first_name' => $patient->first_name,
                    'paternal_last_name' => $patient->paternal_last_name,
                    'maternal_last_name' => $patient->maternal_last_name,
                    'fullName' => $patient->fullName,
                    'full_name' => $patient->fullName,
                    'age' => $patient->age,
                    'birth_date' => $patient->birth_date?->toDateString(),
                    'phone_primary' => $patient->phone_primary,
                    'label' => "{$patient->fullName} (" . ($patient->phone_primary ?? 'Sin teléfono') . ")",
                ];
            });

        $user = $request->user();
        // Unidad activa: la del selector global (sesión, ApplyActiveBranch) o la de ?branch_id. Pasa
        // por scopedBranch: quien no ve todas queda en la suya aunque pida otra (null = todas).
        $selectedBranchId = $user->scopedBranch($request->input('branch_id'));
        // Solo las unidades (y sus equipos) en las que la persona puede agendar.
        $branches = Branch::visibleTo($user)->active()->ordered()->get();

        // Servicios que se ofrecen en la unidad activa (todas si no tiene catálogo restringido).
        $studyTypes = StudyType::where('active', true)->offeredAt($selectedBranchId)->with('modality')->get();
        $doctors = Doctor::active()->get();
        // Dependencias: el precio de cada estudio depende de la dependencia elegida
        // (paridad v1: el modal de cita selecciona Dependencia).
        $payers = Payer::where('active', true)->orderBy('name')->get(['id', 'name']);

        // Recursos (equipos/salas) para la vista por recurso: una columna por equipo.
        $equipment = Equipment::active()
            ->whereIn('branch_id', $branches->pluck('id'))
            ->with('modality:id,code,name')
            ->orderBy('branch_id')
            ->orderBy('sort_order')
            ->get()
            ->map(fn (Equipment $e) => [
                'id' => $e->id,
                'title' => $e->code ?: $e->name,
                'branchId' => $e->branch_id,
                'modalityCode' => $e->modality?->code,
            ]);

        return Inertia::render('Agenda', [
            'patients' => $patients,
            'studyTypes' => $studyTypes,
            'branches' => $branches,
            'doctors' => $doctors,
            'payers' => $payers,
            'equipment' => $equipment,
            'selectedBranchId' => $selectedBranchId,
            'successMessage' => session('success'),
        ]);
    }

    /**
     * Get appointments/studies for the calendar grid as JSON.
     */
    public function events(Request $request)
    {
        $start = $request->input('start', Carbon::now()->startOfMonth()->toDateString());
        $end = $request->input('end', Carbon::now()->endOfMonth()->toDateString());

        // Las citas borradas (canceladas) no ocupan la agenda, como en el sistema anterior.
        $query = Study::with(['patient', 'branch', 'studyTypes.modality', 'payments'])
            ->where('status', '!=', StudyStatus::CANCELADO->value)
            // Las diferidas esperan fecha nueva: no ocupan su horario (lista aparte, AgendaPlanningController).
            ->whereNull('deferred_at');
        $user = $request->user();
        // PA-03: quien puede mover, redimensionar y borrar citas Agendadas (lo cobrado, solo el Admin).
        $canEditAppointments = $user->can('editar-citas') && \App\Support\ViewAccess::allowsCap($user, 'menu.agenda', 'editar');
        $canEditRegistered = $user->can('editar-estudio-registrado');

        // Scoping por unidad (fuente única): casado a su unidad si no ve todas.
        $branchId = $request->user()->scopedBranch($request->input('branch_id'));
        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        if ($start) {
            \App\Support\DayRange::from($query, 'study_date', $start);
        }
        if ($end) {
            \App\Support\DayRange::until($query, 'study_date', $end);
        }

        $studies = $query->get();

        // Mapa de fallback "branch-modality" → primer equipo, para colocar en una
        // columna de la vista por recurso los estudios que aún no tienen equipment_id
        // asignado (datos demo o anteriores). Las citas nuevas sí guardarán equipment_id.
        $equipmentByBranchModality = Equipment::active()
            ->orderBy('sort_order')
            ->get()
            ->groupBy(fn (Equipment $e) => "{$e->branch_id}-{$e->modality_id}");

        $events = $studies->map(function (Study $study) use ($equipmentByBranchModality, $canEditAppointments, $canEditRegistered) {
            $patientName = $study->patient ? $study->patient->fullName : 'Paciente Desconocido';
            $firstType = $study->studyTypes->first();
            $studyTypeNames = $study->studyTypes->pluck('name')->implode(', ');
            $modalityCode = $firstType?->modality?->code;
            $title = "{$patientName} - [{$studyTypeNames}]";

            // Recurso: el equipo asignado, o un fallback por (sucursal, modalidad).
            $resourceId = $study->equipment_id;
            if (! $resourceId && $firstType && $firstType->modality_id) {
                $key = "{$study->branch_id}-{$firstType->modality_id}";
                $resourceId = $equipmentByBranchModality->get($key)?->first()?->id;
            }

            // Fin programado real (paridad v1: start/end); sin valor, 30 min.
            $startAt = $study->study_date;
            $endAt = $study->scheduled_end ?? (clone $startAt)->addMinutes(30);

            return [
                'id' => $study->id,
                'title' => $title,
                'start' => $startAt->toIso8601String(),
                'end' => $endAt->toIso8601String(),
                'resourceIds' => $resourceId ? [$resourceId] : [],
                // Arrastrar y redimensionar: solo citas Agendadas, por quien puede editarlas.
                'editable' => $canEditAppointments && self::appointmentEditableBy($study, $canEditRegistered),
                'extendedProps' => [
                    'patient' => $patientName,
                    'study' => $studyTypeNames,
                    'branch' => $study->branch?->name ?? 'N/A',
                    'branchId' => $study->branch_id,
                    'status' => $study->status->label(),
                    'modalityCode' => $modalityCode,
                    'statusCode' => $study->status->value,
                    'equipmentId' => $study->equipment_id,
                    'doctorId' => $study->doctor_id,
                    'notes' => $study->notes,
                    'editable' => $canEditAppointments && self::appointmentEditableBy($study, $canEditRegistered),
                ],
            ];
        });

        // Bloqueos: eventos de fondo no clicables.
        // equipment_id NULL = bloquea todos los equipos de la sucursal.
        $equipmentByBranch = Equipment::active()->get()->groupBy('branch_id');
        $blocks = AgendaBlock::overlapping(Carbon::parse($start), Carbon::parse($end)->endOfDay())
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get()
            ->map(function (AgendaBlock $block) use ($equipmentByBranch) {
                $resourceIds = $block->equipment_id
                    ? [$block->equipment_id]
                    : $equipmentByBranch->get($block->branch_id, collect())
                        // Bloqueo por modalidad (matriz 2, renglón 54): solo los equipos de esa modalidad.
                        ->when($block->modality_id, fn ($c) => $c->where('modality_id', $block->modality_id))
                        ->pluck('id')->all();

                return [
                    'id' => "block-{$block->id}",
                    'title' => $block->reason ?: 'Reservado',
                    'start' => $block->starts_at->toIso8601String(),
                    'end' => $block->ends_at->toIso8601String(),
                    'display' => 'background',
                    'resourceIds' => $resourceIds,
                    'extendedProps' => [
                        'isBlock' => true,
                        'blockId' => $block->id,
                        'branchId' => $block->branch_id,
                    ],
                ];
            });

        return response()->json($events->concat($blocks)->values());
    }

    /**
     * Crear un bloqueo de agenda (reservar rango sin paciente).
     */
    public function storeBlock(Request $request)
    {
        $validated = $request->validate([
            // Solo unidades activas: una sede dada de baja no recibe citas nuevas.
            'branch_id' => ['required', Rule::exists('branches', 'id')->where('active', true)],
            // El equipo tiene que ser de esa unidad.
            'equipment_id' => ['nullable', Rule::exists('equipment', 'id')->where('branch_id', $request->input('branch_id'))],
            'starts_at' => 'required|date',
            'ends_at' => 'required|date|after:starts_at',
            'reason' => 'nullable|string|max:255',
        ]);
        $this->ensureBranch($validated['branch_id']);
        $this->ensureBranchModule($validated['branch_id'], BranchModule::AGENDA);

        $block = AgendaBlock::create([...$validated, 'created_by' => Auth::id()]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'AGENDA_BLOCK_CREATE',
            'description' => 'Bloqueo de agenda #' . $block->id . ' (' . ($validated['reason'] ?? 'sin motivo') . ')',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Horario reservado correctamente.');
    }

    /**
     * Eliminar un bloqueo de agenda.
     */
    public function destroyBlock(Request $request, int $id)
    {
        $block = AgendaBlock::findOrFail($id);
        $this->ensureBranch($block->branch_id, 404);
        $block->delete();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'AGENDA_BLOCK_DELETE',
            'description' => "Bloqueo de agenda #{$id} eliminado",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Reserva eliminada.');
    }

    /**
     * Buscador de estudios para el modal de cita: escribir → filtrar con el precio
     * de la dependencia elegida (paridad v1 Select2; motor Scout → Meili/database).
     */
    public function searchStudyTypes(Request $request)
    {
        $q = trim((string) $request->input('q', ''));
        $payerId = $request->integer('payer_id') ?: null;
        // Solo lo que ofrece la unidad de la cita (quien no ve todas, siempre la suya).
        $branchId = $request->user()->scopedBranch($request->input('branch_id'));

        if (strlen($q) < 2) {
            return response()->json([]);
        }

        $types = StudyType::search($q)
            ->query(fn ($query) => $query->where('active', true)->offeredAt($branchId)->with('modality:id,code'))
            ->take(10)
            ->get();

        // Precio por dependencia (un solo query para los resultados); quien no cobra no ve precios.
        $prices = $payerId && $request->user()->can('cobrar')
            ? PriceList::where('payer_id', $payerId)
                ->whereIn('study_type_id', $types->pluck('id'))
                ->pluck('price', 'study_type_id')
            : collect();

        return response()->json($types->map(fn (StudyType $t) => [
            'id' => $t->id,
            'name' => $t->name,
            'modalityCode' => $t->modality?->code,
            'durationMinutes' => $t->duration_minutes,
            'price' => $prices->has($t->id) ? (float) $prices->get($t->id) : null,
        ]));
    }

    /**
     * Store a scheduled appointment.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'patient_id' => 'required|exists:patients,id',
            // Solo unidades activas: una sede dada de baja no recibe citas nuevas.
            'branch_id' => ['required', Rule::exists('branches', 'id')->where('active', true)],
            // El equipo tiene que ser de esa unidad.
            'equipment_id' => ['nullable', Rule::exists('equipment', 'id')->where('branch_id', $request->input('branch_id'))],
            'payer_id' => 'nullable|exists:payers,id',
            'study_date' => 'required|date',
            'scheduled_end' => 'nullable|date|after:study_date',
            'study_type_ids' => 'required|array|min:1',
            'study_type_ids.*' => 'exists:study_types,id',
            'doctor_id' => 'nullable|exists:doctors,id',
            'notes' => 'nullable|string',
        ]);
        $this->ensureBranch($validated['branch_id']);
        $this->ensureBranchModule($validated['branch_id'], BranchModule::AGENDA);
        if ($missing = Branch::find($validated['branch_id'])->notOffered($validated['study_type_ids'])) {
            return redirect()->back()->withErrors(['study_type_ids' => self::notOfferedMessage($validated['branch_id'], $missing)]);
        }
        // La sala tiene que hacer esos estudios (cédula 89): asociación explícita o su modalidad.
        if (! empty($validated['equipment_id'])
            && ($roomError = AgendaPlanningController::roomMismatch((int) $validated['equipment_id'], $validated['study_type_ids']))) {
            return redirect()->back()->withErrors(['equipment_id' => $roomError]);
        }

        $startAt = Carbon::parse($validated['study_date']);
        // Fin: el indicado o la suma de las duraciones de los estudios (30 min si no tienen);
        // duración mínima 15 min (regla del PDF).
        $endAt = isset($validated['scheduled_end'])
            ? Carbon::parse($validated['scheduled_end'])
            : AgendaSlotGuard::proposedEnd($startAt, $validated['study_type_ids']);

        if ($startAt->diffInMinutes($endAt) < 15) {
            return redirect()->back()->withErrors([
                'scheduled_end' => 'La duración mínima de una cita es de 15 minutos.',
            ]);
        }

        // Matriz 2, renglón 52: reglas de conflicto entre pruebas y restricciones por paciente.
        if ($conflicts = app(\App\Domain\Agenda\ConflictRules::class)->check((int) $validated['patient_id'], $validated['study_type_ids'], $startAt)) {
            return redirect()->back()->withErrors(['study_type_ids' => implode(' ', $conflicts)]);
        }

        DB::beginTransaction();

        try {
            // Horario de la unidad, bloqueos y capacidad del equipo (bloquea la fila del equipo).
            $slotErrors = app(AgendaSlotGuard::class)->check((int) $validated['branch_id'],
                isset($validated['equipment_id']) ? (int) $validated['equipment_id'] : null, $startAt, $endAt);
            if ($slotErrors !== []) {
                DB::rollBack();

                return redirect()->back()->withErrors($slotErrors);
            }

            // Dependencia elegida en el modal; sin ella, paciente particular: «Público en General» (PV-03).
            $payerId = $validated['payer_id']
                ?? (Payer::where('name', 'Público en General')->first()
                    ?? Payer::where('name', 'like', '%Particular%')->first()
                    ?? Payer::where('active', true)->first()
                    ?? Payer::first())?->id
                ?? 1;

            $study = Study::create([
                'patient_id' => $validated['patient_id'],
                'branch_id' => $validated['branch_id'],
                'equipment_id' => $validated['equipment_id'] ?? null,
                'payer_id' => $payerId,
                'doctor_id' => $validated['doctor_id'],
                'study_date' => $startAt,
                'scheduled_end' => $endAt,
                'status' => StudyStatus::AGENDADO,
                'notes' => $validated['notes'] ?? null,
            ]);

            $study->studyTypes()->attach($validated['study_type_ids']);
            // Nota de la cita como nota de etapa (cédula 101 y 116): la admisión ya no la sobrescribe.
            if (filled($validated['notes'] ?? null)) {
                \App\Models\StudyNote::create(['study_id' => $study->id, 'user_id' => Auth::id(), 'stage' => 'cita', 'body' => trim($validated['notes'])]);
            }

            foreach ($validated['study_type_ids'] as $studyTypeId) {
                // Find price
                $priceEntry = PriceList::where('study_type_id', $studyTypeId)
                    ->where('payer_id', $payerId)
                    ->first();

                $price = $priceEntry ? (float) $priceEntry->price : 0.0;

                // Lookup Fee Rules
                $feeRule = FeeRule::where('active', true)
                    ->where(function ($query) use ($studyTypeId, $payerId) {
                        $query->where(function($q) use ($studyTypeId, $payerId) {
                            $q->where('study_type_id', $studyTypeId)->where('payer_id', $payerId);
                        })->orWhere(function($q) use ($studyTypeId) {
                            $q->where('study_type_id', $studyTypeId)->whereNull('payer_id');
                        })->orWhere(function($q) use ($payerId) {
                            $q->whereNull('study_type_id')->where('payer_id', $payerId);
                        })->orWhere(function($q) {
                            $q->whereNull('study_type_id')->whereNull('payer_id');
                        });
                    })
                    ->orderByRaw('study_type_id DESC, payer_id DESC')
                    ->first();

                $doctorFee = 0.0;
                $technicianFee = 0.0;
                $materialCost = 0.0;

                if ($feeRule) {
                    $feeVal = (float) $feeRule->value;
                    $calculatedFee = $feeRule->calculation_type === 'percentage' 
                        ? ($price * $feeVal / 100.0) 
                        : $feeVal;

                    if ($feeRule->applies_to === 'doctor') {
                        $doctorFee = $calculatedFee;
                    } else if ($feeRule->applies_to === 'technician') {
                        $technicianFee = $calculatedFee;
                    }

                    if ($feeRule->requires_material) {
                        $materialCost = 50.0;
                    }
                }

                StudyCost::create([
                    'study_id' => $study->id,
                    'study_type_id' => $studyTypeId,
                    'price' => $price,
                    'doctor_fee' => $doctorFee,
                    'technician_fee' => $technicianFee,
                    'material_cost' => $materialCost,
                ]);
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'STUDY_SCHEDULE',
                'patient_id' => $validated['patient_id'],
                'study_id' => $study->id,
                'description' => "Cita agendada para el " . Carbon::parse($validated['study_date'])->format('d-m-Y H:i'),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            DB::commit();

            return redirect()->back()->with('success', 'Cita agendada correctamente.');

        } catch (\Exception $e) {
            DB::rollBack();
            // El detalle va al log, no a la pantalla (puede traer SQL o rutas del servidor).
            report($e);

            return redirect()->back()->withErrors(['error' => 'No se pudo agendar la cita. Inténtalo de nuevo.']);
        }
    }

    /**
     * PA-03 (Recepción y Admin): editar,
     * mover (arrastrar) o redimensionar una cita Agendada. Cambia horario, equipo, médico que envía y
     * notas; servicios y convenio se corrigen en la Lista de trabajo. Repite las reglas del alta
     * (horario de la unidad, bloqueos, capacidad del equipo y 15 min mínimos).
     */
    public function update(Request $request, int $id)
    {
        $study = Study::with('payments')->findOrFail($id);
        $this->ensureBranch($study->branch_id, 404);
        $this->ensureBranchModule($study->branch_id, BranchModule::AGENDA);
        if ($error = $this->notEditableReason($request, $study)) {
            return redirect()->back()->withErrors(['error' => $error]);
        }

        $validated = $request->validate([
            'study_date' => 'required|date',
            'scheduled_end' => 'required|date|after:study_date',
            'equipment_id' => ['nullable', Rule::exists('equipment', 'id')->where('branch_id', $study->branch_id)],
            'doctor_id' => 'nullable|exists:doctors,id',
            'notes' => 'nullable|string',
        ]);
        $startAt = Carbon::parse($validated['study_date']);
        $endAt = Carbon::parse($validated['scheduled_end']);
        if ($startAt->diffInMinutes($endAt) < 15) {
            return redirect()->back()->withErrors(['scheduled_end' => 'La duración mínima de una cita es de 15 minutos.']);
        }
        // Lo que no se manda se conserva (arrastrar solo manda horario y equipo).
        $equipmentId = $request->has('equipment_id') ? ($validated['equipment_id'] ?? null) : $study->equipment_id;
        // Mover la cita a otra sala: la sala tiene que hacer sus estudios (cédula 89).
        if ($equipmentId !== null && (int) $equipmentId !== (int) $study->equipment_id
            && ($roomError = AgendaPlanningController::roomMismatch((int) $equipmentId, $study->studyTypes()->pluck('study_types.id')->all()))) {
            return redirect()->back()->withErrors(['equipment_id' => $roomError]);
        }

        // Matriz 2, renglón 52: al mover la cita también se revisan las reglas de conflicto.
        if ($conflicts = app(\App\Domain\Agenda\ConflictRules::class)->check((int) $study->patient_id,
            $study->studyTypes()->pluck('study_types.id')->all(), $startAt, $study->id)) {
            return redirect()->back()->withErrors(['study_date' => implode(' ', $conflicts)]);
        }

        return DB::transaction(function () use ($request, $study, $validated, $startAt, $endAt, $equipmentId) {
            $slotErrors = app(AgendaSlotGuard::class)->check((int) $study->branch_id,
                $equipmentId !== null ? (int) $equipmentId : null, $startAt, $endAt, $study->id);
            if ($slotErrors !== []) {
                return redirect()->back()->withErrors($slotErrors);
            }

            $before = $study->only(['study_date', 'scheduled_end', 'equipment_id', 'doctor_id', 'notes']);
            $study->update([
                'study_date' => $startAt,
                'scheduled_end' => $endAt,
                // Una cita diferida que se reprograma vuelve a estar citada (WorkflowStage).
                'deferred_at' => null,
                'deferred_reason' => null,
                'equipment_id' => $equipmentId,
                'doctor_id' => $request->has('doctor_id') ? ($validated['doctor_id'] ?? null) : $study->doctor_id,
                'notes' => $request->has('notes') ? ($validated['notes'] ?? null) : $study->notes,
            ]);

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'AGENDA_APPOINTMENT_UPDATE',
                'patient_id' => $study->patient_id,
                'study_id' => $study->id,
                'description' => "Cita #{$study->id} reprogramada para el ".$startAt->format('d-m-Y H:i'),
                'old_values' => array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i') : $v, $before),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return redirect()->back()->with('success', 'Cita actualizada.');
        });
    }

    /**
     * PA-03: borrar una cita Agendada desde la agenda. No se elimina el registro (NOM-024): el estudio
     * queda Cancelado con el motivo y la bitácora, y deja libre el horario.
     */
    public function destroy(Request $request, int $id)
    {
        $study = Study::with('payments')->findOrFail($id);
        $this->ensureBranch($study->branch_id, 404);
        $this->ensureBranchModule($study->branch_id, BranchModule::AGENDA);
        if ($error = $this->notEditableReason($request, $study)) {
            return redirect()->back()->withErrors(['error' => $error]);
        }
        $validated = $request->validate(['reason' => 'nullable|string|max:500']);
        $reason = 'Cita borrada desde la agenda'.(filled($validated['reason'] ?? null) ? ': '.trim($validated['reason']) : '');

        $study->update([
            'status' => StudyStatus::CANCELADO,
            'cancel_reason' => $reason,
            'cancelled_at' => Carbon::now(),
            'cancelled_by' => Auth::id(),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'AGENDA_APPOINTMENT_DELETE',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'new_values' => ['cancel_reason' => $reason],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Cita borrada de la agenda.');
    }

    /** ¿Se puede mover o borrar desde la agenda? Solo lo Agendado; lo ya cobrado, solo el Administrador. */
    public static function appointmentEditableBy(Study $study, bool $canEditRegistered): bool
    {
        return $study->status === StudyStatus::AGENDADO && ($canEditRegistered || $study->payments->isEmpty());
    }

    private function notEditableReason(Request $request, Study $study): ?string
    {
        if ($study->status !== StudyStatus::AGENDADO) {
            return 'Solo se modifican o borran desde la agenda las citas Agendadas.';
        }
        if (! self::appointmentEditableBy($study, $request->user()->can('editar-estudio-registrado'))) {
            return 'La cita ya tiene un cobro: solo el Administrador la modifica o la borra.';
        }

        return null;
    }

    /** «Unidad X no ofrece: A, B.» para el formulario. */
    public static function notOfferedMessage(int|string $branchId, array $studyTypeIds): string
    {
        $branch = Branch::find($branchId);
        $names = StudyType::whereKey($studyTypeIds)->orderBy('name')->pluck('name')->implode(', ');

        return ($branch?->displayShortName() ?? 'La unidad')." no ofrece: {$names}.";
    }
}
