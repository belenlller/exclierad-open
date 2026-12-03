<?php

namespace App\Http\Controllers;

use App\Models\Anesthesiologist;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Nurse;
use App\Models\OperatingRoom;
use App\Models\Patient;
use App\Models\Payer;
use App\Enums\StudyStatus;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\Surgeon;
use App\Models\Surgery;
use App\Models\SurgicalChecklist;
use App\Services\StudyCostService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AgendaQX — agenda exclusiva de QUIRÓFANOS. Recicla el patrón de la Agenda radiológica
 * (vista por recurso: una columna por quirófano) pero agenda la entidad `Surgery`, separada
 * de los estudios/citas radiológicas. Gateada por el feature flag `quirofano_enabled`.
 */
class AgendaQxController extends Controller
{
    public function index(Request $request): Response
    {
        $patients = Patient::orderBy('created_at', 'desc')
            ->limit(50)
            ->get()
            ->map(fn (Patient $p) => [
                'id' => $p->id,
                'first_name' => $p->first_name,
                'paternal_last_name' => $p->paternal_last_name,
                'maternal_last_name' => $p->maternal_last_name,
                'fullName' => $p->fullName,
                'full_name' => $p->fullName,
                'age' => $p->age,
                'birth_date' => $p->birth_date?->toDateString(),
                'phone_primary' => $p->phone_primary,
                'label' => "{$p->fullName} (".($p->phone_primary ?? 'Sin teléfono').')',
            ]);

        $branches = Branch::all();
        $payers = Payer::where('active', true)->orderBy('name')->get(['id', 'name']);
        // Servicios del catálogo (study_types) para ligar la cirugía → cobro + insumos + interpretación.
        $services = StudyType::where('active', true)->orderBy('name')->get(['id', 'name']);

        // Personal quirúrgico desde los catálogos SEPARADOS (cirujanos / anestesiólogos / enfermería).
        $mapStaff = fn ($s) => ['id' => $s->id, 'name' => $s->name, 'professional_id' => $s->professional_id];
        $surgeons = Surgeon::active()->orderBy('name')->get()->map($mapStaff);
        $anesthesiologists = Anesthesiologist::active()->orderBy('name')->get()->map($mapStaff);
        $nurses = Nurse::active()->orderBy('name')->get()->map($mapStaff);

        // Recursos = quirófanos (una columna por sala en la vista por recurso).
        $rooms = OperatingRoom::active()
            ->orderBy('branch_id')->orderBy('sort_order')->orderBy('name')
            ->get()
            ->map(fn (OperatingRoom $r) => [
                'id' => $r->id,
                'title' => $r->code ?: $r->name,
                'name' => $r->name,
                'branchId' => $r->branch_id,
                'color' => $r->color,
                'status' => $r->status,
            ]);

        // Unidad efectiva (fuente única): casado a su unidad si no ve todas.
        $selectedBranchId = $request->user()->scopedBranch($request->input('branch_id'));

        return Inertia::render('AgendaQx', [
            'patients' => $patients,
            'branches' => $branches,
            'payers' => $payers,
            'services' => $services,
            'surgeons' => $surgeons,
            'anesthesiologists' => $anesthesiologists,
            'nurses' => $nurses,
            'rooms' => $rooms,
            'statuses' => collect(Surgery::STATUSES)->map(fn ($s) => ['value' => $s, 'label' => $this->statusLabel($s)]),
            'selectedBranchId' => $selectedBranchId,
            'successMessage' => session('success'),
        ]);
    }

    /** Cirugías del rango como eventos del calendario (recurso = quirófano). */
    public function events(Request $request)
    {
        $start = $request->input('start', Carbon::now()->startOfMonth()->toDateString());
        $end = $request->input('end', Carbon::now()->endOfMonth()->toDateString());

        $surgeriesQuery = Surgery::with(['patient', 'branch', 'operatingRoom', 'surgeon', 'anesthesiologist'])
            ->whereDate('scheduled_start', '>=', $start)
            ->whereDate('scheduled_start', '<=', $end);

        // Scoping por unidad (fuente única): casado a su unidad si no ve todas.
        $branchId = $request->user()->scopedBranch($request->input('branch_id'));
        if ($branchId) {
            $surgeriesQuery->where('branch_id', $branchId);
        }

        $surgeries = $surgeriesQuery->get();

        $events = $surgeries->map(function (Surgery $s) {
            $patientName = $s->patient ? $s->patient->fullName : 'Paciente Desconocido';
            $proc = $s->procedure_planned ?: 'Cirugía';
            $startAt = $s->scheduled_start;
            $endAt = $s->scheduled_end ?? (clone $startAt)->addMinutes($s->estimated_minutes ?: 60);

            return [
                'id' => $s->id,
                'title' => "{$patientName} - [{$proc}]",
                'start' => $startAt->toIso8601String(),
                'end' => $endAt->toIso8601String(),
                'resourceIds' => $s->operating_room_id ? [$s->operating_room_id] : [],
                'extendedProps' => [
                    'patient' => $patientName,
                    'procedure' => $proc,
                    'surgeon' => $s->surgeon?->name,
                    'anesthesiologist' => $s->anesthesiologist?->name,
                    'branch' => $s->branch?->name ?? 'N/A',
                    'branchId' => $s->branch_id,
                    'room' => $s->operatingRoom?->name,
                    'status' => $this->statusLabel($s->status),
                    'statusRaw' => $s->status,
                    'priority' => $s->priority,
                    'confirmed' => (bool) $s->confirmed_at,
                    // Hard-stop: la incisión solo se habilita con el Time Out validado.
                    'timeOutReady' => $this->timeOutReady($s),
                    'incisionAt' => $s->incision_at?->toIso8601String(),
                ],
            ];
        });

        return response()->json($events->values());
    }

    /** Programar una cirugía (Hoja de Programación Quirúrgica — núcleo). */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'patient_id' => 'required|exists:patients,id',
            'branch_id' => 'required|exists:branches,id',
            // Servicio del catálogo (study_type): da precio, BOM de insumos e interpretación.
            'study_type_id' => 'required|exists:study_types,id',
            // Dependencia/convenio: requerido para cobrar la cirugía como estudio.
            'payer_id' => 'required|exists:payers,id',
            'operating_room_id' => 'nullable|exists:operating_rooms,id',
            'surgeon_id' => 'nullable|exists:surgeons,id',
            'assistant_surgeon_id' => 'nullable|exists:surgeons,id',
            'anesthesiologist_id' => 'nullable|exists:anesthesiologists,id',
            'instrumentista_id' => 'nullable|exists:nurses,id',
            'circulante_id' => 'nullable|exists:nurses,id',
            'scheduled_start' => 'required|date',
            'scheduled_end' => 'nullable|date|after:scheduled_start',
            'estimated_minutes' => 'nullable|integer|min:5|max:1440',
            'priority' => 'nullable|in:electiva,urgente',
            'asa' => 'nullable|string|max:10',
            'diagnosis_pre' => 'nullable|string|max:255',
            'procedure_planned' => 'nullable|string|max:255',
            'laterality' => 'nullable|string|max:30',
            'anesthesia_type' => 'nullable|string|max:30',
            'notes' => 'nullable|string',
        ]);

        $startAt = Carbon::parse($validated['scheduled_start']);
        $endAt = isset($validated['scheduled_end'])
            ? Carbon::parse($validated['scheduled_end'])
            : (clone $startAt)->addMinutes($validated['estimated_minutes'] ?? 60);

        if ($startAt->diffInMinutes($endAt) < 15) {
            return redirect()->back()->withErrors([
                'scheduled_end' => 'La duración mínima de una cirugía es de 15 minutos.',
            ]);
        }

        $surgery = DB::transaction(function () use ($validated, $request, $startAt, $endAt) {
            // 1) Estudio ligado (espina del sistema). Nace AGENDADO: visible en Lista de
            //    Trabajo (/main) y cobrable en POS; entra a Procedimientos al confirmar.
            $study = Study::create([
                'patient_id' => $validated['patient_id'],
                'branch_id' => $validated['branch_id'],
                'payer_id' => $validated['payer_id'],
                'study_date' => $startAt,
                'status' => StudyStatus::AGENDADO,
                'notes' => $validated['procedure_planned'] ?? $validated['notes'] ?? null,
            ]);
            $study->studyTypes()->attach($validated['study_type_id']);
            app(StudyCostService::class)->build($study, [$validated['study_type_id']], (int) $validated['payer_id']);

            // 2) Cirugía (datos de quirófano/equipo/tiempos), enlazada al estudio.
            $surgery = Surgery::create([
                'study_id' => $study->id,
                'patient_id' => $validated['patient_id'],
                'branch_id' => $validated['branch_id'],
                'operating_room_id' => $validated['operating_room_id'] ?? null,
                'surgeon_id' => $validated['surgeon_id'] ?? null,
                'assistant_surgeon_id' => $validated['assistant_surgeon_id'] ?? null,
                'anesthesiologist_id' => $validated['anesthesiologist_id'] ?? null,
                'instrumentista_id' => $validated['instrumentista_id'] ?? null,
                'circulante_id' => $validated['circulante_id'] ?? null,
                'payer_id' => $validated['payer_id'],
                'scheduled_start' => $startAt,
                'scheduled_end' => $endAt,
                'estimated_minutes' => $validated['estimated_minutes'] ?? null,
                'status' => 'por_confirmar',
                'priority' => $validated['priority'] ?? 'electiva',
                'asa' => $validated['asa'] ?? null,
                'diagnosis_pre' => $validated['diagnosis_pre'] ?? null,
                'procedure_planned' => $validated['procedure_planned'] ?? null,
                'laterality' => $validated['laterality'] ?? null,
                'anesthesia_type' => $validated['anesthesia_type'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'SURGERY_SCHEDULE',
                'patient_id' => $validated['patient_id'],
                'study_id' => $study->id,
                'description' => 'Cirugía #'.$surgery->id.' (estudio #'.$study->id.') programada para el '.$startAt->format('d-m-Y H:i'),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $surgery;
        });

        return redirect()->back()->with('success', 'Cirugía programada: aparece en Lista de Trabajo y se cobra como estudio.');
    }

    /**
     * Reportes quirúrgicos: productividad por cirujano, utilización por quirófano,
     * cancelaciones, y estadísticas por procedimiento y especialidad.
     */
    public function reports(Request $request): Response
    {
        $start = $request->date('start') ?? Carbon::now()->startOfMonth();
        $end = $request->date('end') ?? Carbon::now()->endOfMonth();
        // Fuente única del alcance: quien no ve todas queda en su unidad aunque pida otra.
        $branchId = $request->user()->scopedBranch($request->input('branch_id'));

        $q = Surgery::with(['surgeon', 'operatingRoom'])
            ->whereBetween('scheduled_start', [$start->copy()->startOfDay(), $end->copy()->endOfDay()]);
        if ($branchId) {
            $q->where('branch_id', $branchId);
        }
        $surgeries = $q->get();

        // Minutos de una cirugía: reales (ingreso→salida) si existen; si no, programados; si no, estimados.
        $minutes = function (Surgery $s) {
            if ($s->entered_room_at && $s->exit_at) {
                return max(0, $s->entered_room_at->diffInMinutes($s->exit_at));
            }
            if ($s->scheduled_start && $s->scheduled_end) {
                return max(0, $s->scheduled_start->diffInMinutes($s->scheduled_end));
            }
            return (int) ($s->estimated_minutes ?? 0);
        };

        $total = $surgeries->count();
        $canceladas = $surgeries->where('status', 'cancelada')->count();
        $finalizadas = $surgeries->where('status', 'finalizada')->count();

        // Productividad por cirujano.
        $bySurgeon = $surgeries->groupBy(fn ($s) => $s->surgeon?->name ?? 'Sin asignar')
            ->map(fn ($g, $name) => [
                'name' => $name,
                'count' => $g->count(),
                'minutes' => $g->sum($minutes),
                'avg' => $g->count() ? round($g->sum($minutes) / $g->count()) : 0,
            ])->sortByDesc('count')->values();

        // Utilización por quirófano. Jornada disponible estimada: 12h × días hábiles del rango.
        $days = $start->diffInDays($end) + 1;
        $availableMin = $days * 12 * 60;
        $byRoom = $surgeries->groupBy(fn ($s) => $s->operatingRoom?->name ?? 'Sin quirófano')
            ->map(fn ($g, $name) => [
                'name' => $name,
                'count' => $g->count(),
                'minutes' => $g->sum($minutes),
                'utilization' => $availableMin ? round($g->sum($minutes) / $availableMin * 100, 1) : 0,
            ])->sortByDesc('minutes')->values();

        // Por procedimiento y por especialidad.
        $byProcedure = $surgeries->groupBy(fn ($s) => $s->procedure_planned ?: 'Sin especificar')
            ->map(fn ($g, $name) => ['name' => $name, 'count' => $g->count()])->sortByDesc('count')->take(15)->values();
        $bySpecialty = $surgeries->groupBy(fn ($s) => $s->surgeon?->specialty ?: 'Sin especialidad')
            ->map(fn ($g, $name) => ['name' => $name, 'count' => $g->count()])->sortByDesc('count')->values();

        // Cancelaciones por motivo.
        $cancellations = $surgeries->where('status', 'cancelada')
            ->groupBy(fn ($s) => $s->cancellation_reason ?: 'Sin motivo')
            ->map(fn ($g, $name) => ['reason' => $name, 'count' => $g->count()])->sortByDesc('count')->values();

        return Inertia::render('AgendaQxReports', [
            'filters' => ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'branch_id' => $branchId],
            'branches' => Branch::all(['id', 'name']),
            'kpis' => [
                'total' => $total,
                'finalizadas' => $finalizadas,
                'canceladas' => $canceladas,
                'cancel_rate' => $total ? round($canceladas / $total * 100, 1) : 0,
                'minutes' => $surgeries->sum($minutes),
            ],
            'bySurgeon' => $bySurgeon,
            'byRoom' => $byRoom,
            'byProcedure' => $byProcedure,
            'bySpecialty' => $bySpecialty,
            'cancellations' => $cancellations,
        ]);
    }

    /** Confirmación de paciente (pase de ingreso): ayuno + validación financiera. */
    public function confirm(Request $request, Surgery $surgery)
    {
        $data = $request->validate([
            'fasting_confirmed' => 'nullable|boolean',
            'financial_ok' => 'nullable|boolean',
            'patient_arrived' => 'nullable|boolean',
        ]);

        DB::transaction(function () use ($surgery, $data) {
            $surgery->update([
                'confirmed_at' => now(),
                'confirmed_by' => Auth::id(),
                'fasting_confirmed' => $data['fasting_confirmed'] ?? $surgery->fasting_confirmed,
                'financial_ok' => $data['financial_ok'] ?? $surgery->financial_ok,
                'patient_arrived_at' => ($data['patient_arrived'] ?? false) ? now() : $surgery->patient_arrived_at,
                'status' => $surgery->status === 'por_confirmar' ? 'confirmada' : $surgery->status,
            ]);

            // Confirmado el paciente: el estudio ligado pasa de AGENDADO → EN_PROCESO,
            // con lo que entra a Procedimientos (/interpretations).
            $study = $surgery->study;
            if ($study && $study->status === StudyStatus::AGENDADO) {
                $study->update(['status' => StudyStatus::EN_PROCESO]);
            }
        });

        AuditLog::create([
            'user_id' => Auth::id(), 'action' => 'SURGERY_CONFIRM', 'patient_id' => $surgery->patient_id,
            'study_id' => $surgery->study_id,
            'description' => 'Cirugía #'.$surgery->id.' confirmada (paciente confirmado, pasa a Procedimientos)',
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Cirugía confirmada: el paciente ya aparece en Procedimientos.');
    }

    /** Control transoperatorio: estampa un tiempo quirúrgico y avanza el estatus. */
    public function times(Request $request, Surgery $surgery)
    {
        $data = $request->validate(['mark' => 'required|in:entered_room,anesthesia,incision,closure,exit']);

        // HARD-STOP NOM-004/OMS: la INCISIÓN no se habilita hasta validar la Fase 2 (Time Out /
        // pausa quirúrgica) del checklist de cirugía segura del estudio ligado.
        if ($data['mark'] === 'incision' && ! $this->timeOutReady($surgery)) {
            return redirect()->back()->withErrors([
                'error' => 'No se puede marcar la incisión: falta validar la pausa quirúrgica (Time Out) del checklist de cirugía segura.',
            ]);
        }

        // tiempo → columna y estatus resultante
        $map = [
            'entered_room' => ['entered_room_at', 'en_sala'],
            'anesthesia' => ['anesthesia_start', 'en_sala'],
            'incision' => ['incision_at', 'en_curso'],
            'closure' => ['closure_at', 'en_curso'],
            'exit' => ['exit_at', 'recuperacion'],
        ];
        [$column, $status] = $map[$data['mark']];

        $surgery->update([$column => now(), 'status' => $status]);

        AuditLog::create([
            'user_id' => Auth::id(), 'action' => 'SURGERY_TIME', 'patient_id' => $surgery->patient_id,
            'description' => 'Cirugía #'.$surgery->id.' · '.$data['mark'].' registrado',
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Tiempo registrado.');
    }

    /** Cambiar estatus manualmente (finalizar / cancelar / reprogramar). */
    public function updateStatus(Request $request, Surgery $surgery)
    {
        $data = $request->validate([
            'status' => 'required|in:'.implode(',', Surgery::STATUSES),
            'cancellation_reason' => 'nullable|string|max:255',
        ]);

        $surgery->update([
            'status' => $data['status'],
            'cancellation_reason' => in_array($data['status'], ['cancelada', 'reprogramada'], true) ? ($data['cancellation_reason'] ?? null) : $surgery->cancellation_reason,
        ]);

        AuditLog::create([
            'user_id' => Auth::id(), 'action' => 'SURGERY_STATUS', 'patient_id' => $surgery->patient_id,
            'description' => 'Cirugía #'.$surgery->id.' → '.$this->statusLabel($data['status']),
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Estatus actualizado.');
    }

    /** ¿La pausa quirúrgica (Time Out / Fase 2) del checklist del estudio está validada? */
    private function timeOutReady(Surgery $surgery): bool
    {
        if (! $surgery->study_id) {
            return true; // sin estudio ligado no hay checklist que exigir (legado)
        }
        $checklist = SurgicalChecklist::where('study_id', $surgery->study_id)->first();
        if (! $checklist) {
            return false;
        }
        $done = $checklist->time_out ?? [];

        return count($done) === count(SurgicalChecklist::ITEMS['time_out']);
    }

    private function statusLabel(string $status): string
    {
        return [
            'por_confirmar' => 'Por confirmar',
            'confirmada' => 'Confirmada',
            'programada' => 'Programada',
            'en_sala' => 'En sala',
            'en_curso' => 'En curso',
            'recuperacion' => 'Recuperación',
            'finalizada' => 'Finalizada',
            'cancelada' => 'Cancelada',
            'reprogramada' => 'Reprogramada',
        ][$status] ?? ucfirst($status);
    }
}
