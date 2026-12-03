<?php

namespace App\Http\Controllers;

use App\Domain\Hemodialysis\DialysisScheduler;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Concerns\GuardsDialysisSession;
use App\Models\Branch;
use App\Models\DialysisSchedule;
use App\Models\DialysisSession;
use App\Models\DialysisStation;
use App\Models\HemodialysisNote;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use App\Support\Hemodialysis;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Hemodiálisis — tablero de turnos (ocupación por día, turno y puesto), esquemas recurrentes,
 * sesiones sueltas, mover o cancelar una sesión y catálogo de puestos (sillones o camas).
 * Las reglas de cupo viven en DialysisScheduler; aquí se valida, se acota a la unidad del usuario
 * y se deja la bitácora.
 */
class HemodialysisController extends Controller
{
    use GuardsDialysisSession;

    public function __construct(private readonly DialysisScheduler $scheduler) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $branchId = $user->scopedBranch($request->input('branch_id'));
        $day = $this->parseDay($request->input('dia'));
        $weekStart = $day->copy()->startOfWeek(Carbon::MONDAY);
        $weekEnd = $weekStart->copy()->addDays(6);

        $stations = DialysisStation::inBranch($branchId)->orderBy('sort_order')->orderBy('name')->get();
        $capacity = $stations->where('active', true)->count();

        $sessions = DialysisSession::query()
            ->whereBetween('session_date', [$weekStart->toDateString(), $weekEnd->toDateString()])
            ->whereHas('study', fn ($q) => $q->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId)))
            ->with([
                'study:id,patient_id,payer_id,branch_id,status,cancel_reason',
                'study.patient:id,first_name,paternal_last_name,maternal_last_name',
                'study.payer:id,name',
                'study.currentHemodialysisNote:id,study_id,nurse_signed_at,physician_signed_at',
                'schedule:id,weekdays,shift',
            ])
            ->orderBy('shift')
            ->get();
        $rows = $sessions->map(fn (DialysisSession $s) => $this->sessionRow($s))
            ->concat($this->importedSessionRows($branchId, $weekStart, $weekEnd))
            ->values();

        // Ocupación de la semana: sesiones no canceladas por (día, turno) contra los puestos activos.
        // Cuenta también las registradas como estudio fuera del módulo (BM-03).
        $occupancy = [];
        foreach (range(0, 6) as $i) {
            $date = $weekStart->copy()->addDays($i)->toDateString();
            foreach (array_keys(Hemodialysis::shifts()) as $shift) {
                $occupancy[$date][$shift] = $rows->filter(fn ($r) => $r['date'] === $date
                    && $r['shift'] === $shift && ! $r['cancelled'])->count();
            }
        }

        $dayKey = $day->toDateString();

        return Inertia::render('Hemodialisis/Index', [
            'day' => $dayKey,
            'week' => collect(range(0, 6))->map(fn ($i) => $weekStart->copy()->addDays($i))->map(fn (Carbon $d) => [
                'date' => $d->toDateString(),
                'label' => Hemodialysis::WEEKDAYS[$d->dayOfWeekIso].' '.$d->format('d/m'),
                'name' => Hemodialysis::WEEKDAY_NAMES[$d->dayOfWeekIso],
            ])->values(),
            'shifts' => Hemodialysis::shiftsForUi(),
            'capacity' => $capacity,
            'occupancy' => $occupancy,
            'stations' => $stations->map(fn (DialysisStation $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'kind' => $s->kind,
                'kind_label' => DialysisStation::KINDS[$s->kind] ?? $s->kind,
                'machine' => $s->machine,
                'active' => $s->active,
                'sort_order' => $s->sort_order,
                'branch_id' => $s->branch_id,
            ])->values(),
            'sessions' => $rows->where('date', $dayKey)->values(),
            'schedules' => $this->activeSchedules($branchId),
            'catalogs' => [
                'sessionTypes' => Hemodialysis::sessionTypeScope(StudyType::query()->where('active', true))->orderBy('name')->get(['id', 'name']),
                'payers' => Payer::where('active', true)->orderBy('name')->get(['id', 'name']),
                'physicians' => User::whereIn('role', [UserRole::MEDICO->value, UserRole::DOCTOR_EXTERNO->value])
                    ->where('active', true)->orderBy('name')->get(['id', 'name']),
                'branches' => $branchId === null ? Branch::orderBy('name')->get(['id', 'name']) : Branch::whereKey($branchId)->get(['id', 'name']),
                'kinds' => DialysisStation::KINDS,
                'weekdays' => Hemodialysis::WEEKDAYS,
                'maxDays' => (int) config('hemodialisis.max_dias_esquema'),
            ],
            'can' => [
                'agendar' => Gate::allows('agendar-hemodialisis'),
                'editar' => Gate::allows('agendar-hemodialisis') && Gate::allows('editar'),
                'registrar' => Gate::allows('registrar-sesion-hemodialisis'),
                'puestos' => Gate::allows('es-admin'),
            ],
        ]);
    }

    // ── Esquemas y sesiones ───────────────────────────────────────────────────────────────────

    public function storeSchedule(Request $request): RedirectResponse
    {
        $data = $request->validate([
            ...$this->slotRules(),
            'weekdays' => ['required', 'array', 'min:1', 'max:7'],
            'weekdays.*' => ['integer', 'between:1,7'],
            'starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.today()->subDays((int) config('hemodialisis.dias_atras'))->toDateString()],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [], $this->attributeNames());

        $maxDays = (int) config('hemodialisis.max_dias_esquema');
        if (Carbon::parse($data['starts_on'])->diffInDays(Carbon::parse($data['ends_on'])) > $maxDays) {
            throw ValidationException::withMessages(['ends_on' => "Un esquema abarca a lo más {$maxDays} días; al terminar se crea otro."]);
        }
        $data['branch_id'] = $this->branchFor($request, $data['station_id'] ?? null);

        $schedule = $this->scheduler->createSchedule($data, $request->user());
        $studyIds = $schedule->sessions()->pluck('study_id')->all();

        $this->audit($request, 'HD_SCHEDULE_CREATE',
            "Esquema de hemodiálisis #{$schedule->id}: {$schedule->label()}, ".count($studyIds).' sesiones del '
            .$schedule->starts_on->format('d/m/Y').' al '.$schedule->ends_on->format('d/m/Y'),
            $schedule->patient_id, null, ['schedule_id' => $schedule->id, 'study_ids' => $studyIds]);

        return back()->with('success', 'Esquema creado: '.count($studyIds).' sesiones agendadas.');
    }

    public function storeSession(Request $request): RedirectResponse
    {
        $data = $request->validate([
            ...$this->slotRules(),
            'session_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.today()->subDays((int) config('hemodialisis.dias_atras'))->toDateString()],
        ], [], $this->attributeNames());
        $data['branch_id'] = $this->branchFor($request, $data['station_id'] ?? null);

        $session = $this->scheduler->createSingle($data, $request->user());

        $this->audit($request, 'HD_SESSION_CREATE',
            'Sesión de hemodiálisis suelta el '.Carbon::parse($session->session_date)->format('d/m/Y').', '.Hemodialysis::shiftLabel($session->shift),
            (int) $data['patient_id'], $session->study_id);

        return back()->with('success', 'Sesión agendada.');
    }

    public function moveSession(Request $request, DialysisSession $session): RedirectResponse
    {
        $this->guardBranch($request, $session->study->branch_id);
        $data = $request->validate([
            'session_date' => ['required', 'date_format:Y-m-d'],
            'shift' => ['required', 'integer', Rule::in(array_keys(Hemodialysis::shifts()))],
            'station_id' => ['nullable', 'integer', Rule::exists('dialysis_stations', 'id')->where('active', true)],
            'reason' => ['nullable', 'string', 'max:255'],
        ], [], $this->attributeNames());
        $stationId = isset($data['station_id']) ? (int) $data['station_id'] : null;
        $this->assertStationInScope($request, $stationId, $session->study->branch_id);

        $before = ['fecha' => $session->session_date, 'turno' => $session->shift, 'puesto' => $session->station_id];
        $this->scheduler->move($session, $data['session_date'], (int) $data['shift'], $stationId, $data['reason'] ?? null, $request->user());

        $this->audit($request, 'HD_SESSION_MOVE',
            'Sesión movida al '.Carbon::parse($data['session_date'])->format('d/m/Y').', '.Hemodialysis::shiftLabel((int) $data['shift'])
            .($session->dialysis_schedule_id ? " (esquema #{$session->dialysis_schedule_id} sin cambios)" : ''),
            $session->study->patient_id, $session->study_id,
            ['fecha' => $data['session_date'], 'turno' => (int) $data['shift'], 'puesto' => $stationId, 'motivo' => $data['reason'] ?? null],
            $before);

        return back()->with('success', 'Sesión movida. El resto del esquema no cambió.');
    }

    public function cancelSession(Request $request, DialysisSession $session): RedirectResponse
    {
        $this->guardBranch($request, $session->study->branch_id);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], [], ['reason' => 'motivo']);

        $this->scheduler->cancel($session, $data['reason'], $request->user());

        $this->audit($request, 'HD_SESSION_CANCEL',
            'Sesión del '.Carbon::parse($session->session_date)->format('d/m/Y').' cancelada: '.$data['reason'],
            $session->study->patient_id, $session->study_id, ['cancel_reason' => $data['reason']]);

        return back()->with('success', 'Sesión cancelada. El resto del esquema sigue igual.');
    }

    public function endSchedule(Request $request, DialysisSchedule $schedule): RedirectResponse
    {
        $this->guardBranch($request, $schedule->branch_id);
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:255'],
        ], [], ['from' => 'fecha', 'reason' => 'motivo']);

        $cancelled = $this->scheduler->endSchedule($schedule, Carbon::parse($data['from']), $data['reason'], $request->user());

        $this->audit($request, 'HD_SCHEDULE_END',
            "Esquema #{$schedule->id} terminado desde el ".Carbon::parse($data['from'])->format('d/m/Y').": {$data['reason']} ({$cancelled} sesiones canceladas)",
            $schedule->patient_id, null, ['schedule_id' => $schedule->id, 'cancelled' => $cancelled]);

        return back()->with('success', "Esquema terminado: {$cancelled} sesiones pendientes canceladas.");
    }

    // ── Puestos (sillones o camas) ────────────────────────────────────────────────────────────

    public function storeStation(Request $request): RedirectResponse
    {
        $branchId = $this->branchFor($request, null, $request->integer('branch_id') ?: null);
        $data = $request->validate($this->stationRules($branchId), [], $this->stationAttributes());

        $station = DialysisStation::create([...$data, 'branch_id' => $branchId, 'active' => true]);
        $this->audit($request, 'HD_STATION_CREATE', "Puesto de hemodiálisis «{$station->name}» dado de alta", null, null, $station->only(['name', 'kind', 'machine']));

        return back()->with('success', 'Puesto agregado.');
    }

    public function updateStation(Request $request, DialysisStation $station): RedirectResponse
    {
        $this->guardBranch($request, $station->branch_id);
        $data = $request->validate([
            ...$this->stationRules($station->branch_id, $station->id),
            'active' => ['required', 'boolean'],
        ], [], $this->stationAttributes());

        $before = $station->only(['name', 'kind', 'machine', 'active', 'sort_order']);
        $station->update($data);
        $this->audit($request, 'HD_STATION_UPDATE', "Puesto de hemodiálisis «{$station->name}» actualizado", null, null,
            $station->only(['name', 'kind', 'machine', 'active', 'sort_order']), $before);

        return back()->with('success', 'Puesto actualizado.');
    }

    // ── Internos ──────────────────────────────────────────────────────────────────────────────

    private function parseDay(?string $value): Carbon
    {
        if ($value && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            try {
                return Carbon::createFromFormat('Y-m-d', $value)->startOfDay();
            } catch (\Throwable) {
                // fecha inválida: hoy
            }
        }

        return today();
    }

    /** Reglas comunes de un lugar en la agenda (paciente, turno, puesto, servicio y convenio). */
    private function slotRules(): array
    {
        return [
            'patient_id' => ['required', 'integer', 'exists:patients,id'],
            'shift' => ['required', 'integer', Rule::in(array_keys(Hemodialysis::shifts()))],
            'station_id' => ['nullable', 'integer', Rule::exists('dialysis_stations', 'id')->where('active', true)],
            'study_type_id' => ['required', 'integer', function ($attribute, $value, $fail) {
                if (! Hemodialysis::sessionTypeScope(StudyType::query()->whereKey($value)->where('active', true))->exists()) {
                    $fail('Elige un servicio de hemodiálisis activo del catálogo.');
                }
            }],
            'payer_id' => ['required', 'integer', Rule::exists('payers', 'id')->where('active', true)],
            'physician_id' => ['nullable', 'integer', Rule::exists('users', 'id')
                ->whereIn('role', [UserRole::MEDICO->value, UserRole::DOCTOR_EXTERNO->value])],
        ];
    }

    private function attributeNames(): array
    {
        return [
            'patient_id' => 'paciente', 'shift' => 'turno', 'station_id' => 'puesto', 'study_type_id' => 'servicio',
            'payer_id' => 'convenio', 'physician_id' => 'médico', 'weekdays' => 'días', 'starts_on' => 'inicio',
            'ends_on' => 'fin', 'session_date' => 'fecha', 'reason' => 'motivo', 'notes' => 'notas',
        ];
    }

    /**
     * Unidad de la sesión: la del puesto; sin puesto, la pedida (solo quien ve todas) o la del usuario;
     * como último recurso la primera unidad (instalación de una sola unidad).
     */
    private function branchFor(Request $request, ?int $stationId, ?int $requested = null): int
    {
        $scope = $request->user()->scopedBranch();
        if ($stationId) {
            $branchId = (int) DialysisStation::whereKey($stationId)->value('branch_id');
        } else {
            $branchId = $scope ?? $requested ?? $request->user()->branch_id ?? Branch::orderBy('id')->value('id');
        }
        abort_if(! $branchId || ($scope !== null && (int) $branchId !== $scope), 404);

        return (int) $branchId;
    }

    private function assertStationInScope(Request $request, ?int $stationId, mixed $studyBranchId): void
    {
        if ($stationId && (int) DialysisStation::whereKey($stationId)->value('branch_id') !== (int) $studyBranchId) {
            throw ValidationException::withMessages(['station_id' => 'El puesto es de otra unidad.']);
        }
    }

    private function stationRules(int $branchId, ?int $ignoreId = null): array
    {
        return [
            'name' => ['required', 'string', 'max:60', Rule::unique('dialysis_stations', 'name')->where('branch_id', $branchId)->ignore($ignoreId)],
            'kind' => ['required', Rule::in(array_keys(DialysisStation::KINDS))],
            'machine' => ['nullable', 'string', 'max:120'],
            'sort_order' => ['nullable', 'integer', 'between:0,999'],
        ];
    }

    private function stationAttributes(): array
    {
        return ['name' => 'nombre', 'kind' => 'tipo', 'machine' => 'máquina', 'sort_order' => 'orden', 'active' => 'activo'];
    }

    private function sessionRow(DialysisSession $s): array
    {
        $study = $s->study;
        $note = $study->currentHemodialysisNote;

        return [
            'id' => $s->id,
            'study_id' => $study->id,
            'date' => $s->session_date,
            'shift' => $s->shift,
            'station_id' => $s->station_id,
            'patient' => ['id' => $study->patient_id, 'name' => $study->patient?->full_name],
            'payer' => $study->payer?->name,
            'status' => $study->status?->value,
            'status_label' => $study->status?->label(),
            'cancelled' => $study->status === StudyStatus::CANCELADO,
            'cancel_reason' => $study->cancel_reason,
            'imported' => false,
            'moved' => $s->moved_at !== null,
            'move_reason' => $s->move_reason,
            'schedule_id' => $s->dialysis_schedule_id,
            'schedule' => $s->schedule ? Hemodialysis::weekdaysLabel($s->schedule->weekdays ?? []) : null,
            'note_state' => $note?->state(),
            'note_label' => HemodialysisNote::stateLabel($note?->state()),
        ];
    }

    /**
     * BM-03: sesiones registradas como estudio fuera del módulo (por ejemplo, traídas de otro sistema):
     * estudios con un tipo de sesión de hemodiálisis (config hemodialisis.tipo_sesion), sin renglón en
     * dialysis_sessions, que el tablero no veía si solo leía dialysis_sessions. Aquí se leen tal cual: el turno se deduce de la hora del estudio,
     * van «Sin puesto» y en solo lectura (no se mueven ni cancelan desde el tablero).
     */
    private function importedSessionRows(?int $branchId, Carbon $weekStart, Carbon $weekEnd): \Illuminate\Support\Collection
    {
        return Study::query()
            ->whereBetween('study_date', [$weekStart->copy()->startOfDay(), $weekEnd->copy()->endOfDay()])
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->whereDoesntHave('dialysisSession')
            ->whereHas('studyTypes', fn ($t) => Hemodialysis::sessionTypeScope($t))
            ->with([
                'patient:id,first_name,paternal_last_name,maternal_last_name',
                'payer:id,name',
                'currentHemodialysisNote:id,study_id,nurse_signed_at,physician_signed_at',
            ])
            ->withExists(['interpretations as has_legacy_note' => fn ($q) => $q->where('is_current', true)])
            ->orderBy('study_date')
            ->limit(2000)
            ->get()
            ->map(function (Study $study) {
                $note = $study->currentHemodialysisNote;
                $state = $note?->state() ?? ($study->has_legacy_note ? 'anterior' : null);

                return [
                    'id' => 'anterior-'.$study->id,
                    'study_id' => $study->id,
                    'date' => $study->study_date->toDateString(),
                    'shift' => Hemodialysis::shiftAt($study->study_date),
                    'station_id' => null,
                    'patient' => ['id' => $study->patient_id, 'name' => $study->patient?->full_name],
                    'payer' => $study->payer?->name,
                    'status' => $study->status?->value,
                    'status_label' => $study->status?->label(),
                    'cancelled' => $study->status === StudyStatus::CANCELADO,
                    'cancel_reason' => $study->cancel_reason,
                    'imported' => true,
                    'moved' => false,
                    'move_reason' => null,
                    'schedule_id' => null,
                    'schedule' => null,
                    'note_state' => $state,
                    'note_label' => HemodialysisNote::stateLabel($state),
                ];
            });
    }

    private function activeSchedules(?int $branchId): array
    {
        return DialysisSchedule::query()
            ->whereNull('ended_at')
            ->whereDate('ends_on', '>=', today()->toDateString())
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->with(['patient:id,first_name,paternal_last_name,maternal_last_name', 'station:id,name', 'studyType:id,name', 'payer:id,name', 'physician:id,name'])
            ->withCount(['sessions as pending_count' => fn ($q) => $q->whereDate('session_date', '>=', today()->toDateString())
                ->whereHas('study', fn ($s) => $s->where('status', StudyStatus::AGENDADO->value))])
            ->orderBy('shift')
            ->limit(300)
            ->get()
            ->map(fn (DialysisSchedule $s) => [
                'id' => $s->id,
                'patient' => ['id' => $s->patient_id, 'name' => $s->patient?->full_name],
                'label' => $s->label(),
                'weekdays' => Hemodialysis::weekdaysLabel($s->weekdays ?? []),
                'shift' => $s->shift,
                'station' => $s->station?->name,
                'study_type' => $s->studyType?->name,
                'payer' => $s->payer?->name,
                'physician' => $s->physician?->name,
                'starts_on' => $s->starts_on->toDateString(),
                'ends_on' => $s->ends_on->toDateString(),
                'pending' => $s->pending_count,
                'notes' => $s->notes,
            ])
            ->sortBy(fn ($r) => $r['patient']['name'])
            ->values()
            ->all();
    }
}
