<?php

namespace App\Http\Controllers;

use App\Domain\Agenda\AgendaSlotGuard;
use App\Domain\Agenda\RoomFinder;
use App\Enums\BranchModule;
use App\Enums\StudyStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Equipment;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyNote;
use App\Models\StudyType;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Agenda por disponibilidad (cédula 86, 88, 89, 93 y 95): salas que hacen cada estudio con sus huecos,
 * siguiente cita disponible, varias citas o una serie para el mismo paciente desde una sola ventana, y la
 * lista de citas diferidas por reprogramar. Responde JSON para el diálogo de la agenda.
 */
class AgendaPlanningController extends Controller
{
    /** Tope de citas por alta (varias citas por la serie). */
    private const MAX_APPOINTMENTS = 60;

    public function __construct(private readonly RoomFinder $rooms) {}

    /** GET /agenda/disponibilidad?branch_id&study_type_ids[]&date */
    public function availability(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => 'required|integer|exists:branches,id',
            'study_type_ids' => 'required|array|min:1',
            'study_type_ids.*' => 'integer|exists:study_types,id',
            'date' => 'required|date',
        ]);
        $this->ensureBranch($data['branch_id']);

        return response()->json([
            'duration_minutes' => $this->rooms->duration($data['study_type_ids']),
            'rooms' => $this->rooms->availability((int) $data['branch_id'], $data['study_type_ids'], Carbon::parse($data['date'])),
        ]);
    }

    /** GET /agenda/siguiente?branch_id&study_type_ids[]&from&equipment_id */
    public function next(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => 'required|integer|exists:branches,id',
            'study_type_ids' => 'required|array|min:1',
            'study_type_ids.*' => 'integer|exists:study_types,id',
            'from' => 'nullable|date',
            'equipment_id' => 'nullable|integer|exists:equipment,id',
        ]);
        $this->ensureBranch($data['branch_id']);
        $from = isset($data['from']) ? Carbon::parse($data['from'])->max(Carbon::now()) : Carbon::now();
        $slot = $this->rooms->next((int) $data['branch_id'], $data['study_type_ids'], $from,
            isset($data['equipment_id']) ? (int) $data['equipment_id'] : null);

        return $slot
            ? response()->json($slot)
            : response()->json(['error' => 'No hay sala libre para ese estudio en los próximos 60 días.'], 404);
    }

    /**
     * POST /agenda/citas-multiples: una o varias citas del mismo paciente en días y horarios distintos,
     * cada una con sus estudios y su sala (o sala automática), y opcionalmente repetidas como serie. Todo o
     * nada: si una cita no cabe, no se crea ninguna y el error dice cuál.
     */
    public function storeBatch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'patient_id' => 'required|exists:patients,id',
            'branch_id' => ['required', Rule::exists('branches', 'id')->where('active', true)],
            'payer_id' => 'nullable|exists:payers,id',
            'doctor_id' => 'nullable|exists:doctors,id',
            'notes' => 'nullable|string|max:2000',
            'priority' => ['nullable', Rule::in(['normal', 'urgente'])],
            'appointments' => 'required|array|min:1|max:20',
            'appointments.*.study_type_ids' => 'required|array|min:1',
            'appointments.*.study_type_ids.*' => 'integer|exists:study_types,id',
            'appointments.*.study_date' => 'required|date',
            'appointments.*.scheduled_end' => 'nullable|date',
            'appointments.*.equipment_id' => ['nullable', 'integer', Rule::exists('equipment', 'id')->where('branch_id', $request->input('branch_id'))],
            'appointments.*.auto_room' => 'sometimes|boolean',
            'series' => 'nullable|array',
            'series.every_days' => 'required_with:series|integer|min:1|max:90',
            'series.count' => 'required_with:series|integer|min:2|max:30',
        ]);
        $branchId = (int) $data['branch_id'];
        $this->ensureBranch($branchId);
        $this->ensureBranchModule($branchId, BranchModule::AGENDA);
        $branch = Branch::find($branchId);

        $planned = $this->expand($data['appointments'], $data['series'] ?? null);
        if (count($planned) > self::MAX_APPOINTMENTS) {
            throw ValidationException::withMessages(['series' => 'Son demasiadas citas en una sola alta (máximo '.self::MAX_APPOINTMENTS.').']);
        }
        foreach ($planned as $i => $p) {
            if ($missing = $branch->notOffered($p['study_type_ids'])) {
                throw ValidationException::withMessages(["appointments.{$p['source']}.study_type_ids" => AgendaController::notOfferedMessage($branchId, $missing)]);
            }
        }

        $payerId = $data['payer_id'] ?? (Payer::where('name', 'Público en General')->first()
            ?? Payer::where('active', true)->first() ?? Payer::first())?->id;
        $group = (string) Str::uuid();

        $created = DB::transaction(function () use ($planned, $data, $branchId, $payerId, $group, $request) {
            $guard = app(AgendaSlotGuard::class);
            $out = [];
            foreach ($planned as $i => $p) {
                $label = 'Cita '.($i + 1).' ('.$p['start']->format('d/m/Y H:i').')';
                $end = $p['end'] ?? AgendaSlotGuard::proposedEnd($p['start'], $p['study_type_ids']);
                if ($p['start']->diffInMinutes($end, false) < 15) {
                    throw ValidationException::withMessages(["appointments.{$p['source']}.scheduled_end" => "{$label}: la duración mínima de una cita es de 15 minutos."]);
                }
                $roomId = $this->chooseRoom($branchId, $p, $end, $guard, $label);
                if ($errors = $guard->check($branchId, $roomId, $p['start'], $end)) {
                    throw ValidationException::withMessages(["appointments.{$p['source']}.study_date" => "{$label}: ".implode(' ', $errors)]);
                }
                // Matriz 2, renglón 52: reglas de conflicto (las citas anteriores de esta alta ya están creadas).
                if ($conflicts = app(\App\Domain\Agenda\ConflictRules::class)->check((int) $data['patient_id'], $p['study_type_ids'], $p['start'])) {
                    throw ValidationException::withMessages(["appointments.{$p['source']}.study_type_ids" => "{$label}: ".implode(' ', $conflicts)]);
                }

                $study = Study::create([
                    'patient_id' => $data['patient_id'],
                    'branch_id' => $branchId,
                    'equipment_id' => $roomId,
                    'payer_id' => $payerId,
                    'doctor_id' => $data['doctor_id'] ?? null,
                    'study_date' => $p['start'],
                    'scheduled_end' => $end,
                    'status' => StudyStatus::AGENDADO,
                    'notes' => $data['notes'] ?? null,
                    'priority' => $data['priority'] ?? 'normal',
                    'appointment_group' => $group,
                    'group_index' => $i + 1,
                ]);
                $study->studyTypes()->attach($p['study_type_ids']);
                app(\App\Services\StudyCostService::class)->build($study, $p['study_type_ids'], (int) $payerId);
                if (filled($data['notes'] ?? null)) {
                    StudyNote::create(['study_id' => $study->id, 'user_id' => $request->user()->id, 'stage' => 'cita', 'body' => trim($data['notes'])]);
                }
                AuditLog::create([
                    'user_id' => $request->user()->id,
                    'action' => 'STUDY_SCHEDULE',
                    'patient_id' => $study->patient_id,
                    'study_id' => $study->id,
                    'description' => 'Cita agendada para el '.$p['start']->format('d-m-Y H:i')." (alta múltiple {$group}, ".($i + 1).' de '.count($planned).')',
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
                $out[] = ['id' => $study->id, 'start' => $p['start']->toIso8601String(), 'end' => $end->toIso8601String(), 'equipment_id' => $roomId];
            }

            return $out;
        });

        return response()->json(['group' => $group, 'created' => $created], 201);
    }

    /** GET /agenda/diferidas: citas pospuestas que esperan fecha nueva (cédula 80). */
    public function deferred(Request $request): JsonResponse
    {
        $branchId = $request->user()->scopedBranch($request->input('branch_id'));
        $studies = Study::with(['patient', 'studyTypes:id,name'])
            ->where('status', StudyStatus::AGENDADO->value)->whereNotNull('deferred_at')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('deferred_at')->limit(200)->get();

        return response()->json($studies->map(fn (Study $s) => [
            'id' => $s->id,
            'patient' => $s->patient?->full_name,
            'studies' => $s->studyTypes->pluck('name')->implode(', '),
            'study_type_ids' => $s->studyTypes->pluck('id'),
            'branch_id' => $s->branch_id,
            'equipment_id' => $s->equipment_id,
            'original_date' => $s->study_date?->toIso8601String(),
            'deferred_at' => $s->deferred_at?->toIso8601String(),
            'reason' => $s->deferred_reason,
            // Matriz 2, renglón 55: duración para soltarla en la agenda con arrastrar y soltar.
            'minutes' => $s->study_date && $s->scheduled_end ? max(15, (int) $s->study_date->diffInMinutes($s->scheduled_end)) : 30,
        ]));
    }

    /**
     * @param  list<array<string, mixed>>  $appointments
     * @return list<array{source: int, study_type_ids: list<int>, start: Carbon, end: ?Carbon, equipment_id: ?int, auto_room: bool}>
     */
    private function expand(array $appointments, ?array $series): array
    {
        $repeat = $series ? (int) $series['count'] : 1;
        $every = $series ? (int) $series['every_days'] : 0;
        $out = [];
        foreach ($appointments as $idx => $a) {
            for ($n = 0; $n < $repeat; $n++) {
                $start = Carbon::parse($a['study_date'])->addDays($n * $every);
                $end = isset($a['scheduled_end']) ? Carbon::parse($a['scheduled_end'])->addDays($n * $every) : null;
                $out[] = [
                    'source' => (int) $idx,
                    'study_type_ids' => array_values(array_map('intval', $a['study_type_ids'])),
                    'start' => $start,
                    'end' => $end,
                    'equipment_id' => isset($a['equipment_id']) ? (int) $a['equipment_id'] : null,
                    'auto_room' => (bool) ($a['auto_room'] ?? false),
                ];
            }
        }
        usort($out, fn ($x, $y) => $x['start'] <=> $y['start']);

        return $out;
    }

    /** Sala pedida (que haga esos estudios) o, con sala automática, la primera libre que los haga. */
    private function chooseRoom(int $branchId, array $p, Carbon $end, AgendaSlotGuard $guard, string $label): ?int
    {
        $field = "appointments.{$p['source']}.equipment_id";
        if ($p['equipment_id']) {
            if ($error = self::roomMismatch($p['equipment_id'], $p['study_type_ids'])) {
                throw ValidationException::withMessages([$field => "{$label}: {$error}"]);
            }

            return $p['equipment_id'];
        }
        if (! $p['auto_room']) {
            return null;
        }
        foreach ($this->rooms->rooms($branchId, $p['study_type_ids']) as $room) {
            if ($guard->check($branchId, $room->id, $p['start'], $end) === []) {
                return $room->id;
            }
        }

        throw ValidationException::withMessages([$field => "{$label}: ninguna sala que haga esos estudios está libre en ese horario."]);
    }

    /** «La sala X no hace: A.» si la sala no hace alguno de los estudios (cédula 89); null si los hace todos. */
    public static function roomMismatch(int $equipmentId, array $studyTypeIds): ?string
    {
        $room = Equipment::with('studyTypes:study_types.id')->find($equipmentId);
        if (! $room) {
            return null;
        }
        $missing = StudyType::whereKey($studyTypeIds)->get(['id', 'name', 'modality_id'])
            ->reject(fn (StudyType $t) => RoomFinder::roomDoes($room, $t));

        return $missing->isEmpty() ? null
            : 'La sala '.($room->code ?: $room->name).' no hace: '.$missing->pluck('name')->sort()->implode(', ').'.';
    }
}
