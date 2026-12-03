<?php

namespace App\Domain\Agenda;

use App\Enums\StudyStatus;
use App\Models\AgendaBlock;
use App\Models\BranchHour;
use App\Models\Equipment;
use App\Models\Study;
use App\Models\StudyType;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Salas y huecos libres por tipo de estudio (cédula 89, 93 y 95).
 *
 * Qué sala hace un estudio: la que lo tiene asociado (`equipment_study_type`) o, si la sala no tiene
 * asociaciones, la de su misma modalidad. Los huecos libres siguen las mismas reglas que AgendaSlotGuard
 * (horario de la unidad, bloqueos y capacidad de la sala), pero calculadas en memoria por día para poder
 * buscar la siguiente cita en semanas sin una consulta por hueco. Al reservar, el alta vuelve a pasar por
 * AgendaSlotGuard dentro de su transacción, así que esta búsqueda solo propone.
 */
class RoomFinder
{
    /** Paso de la búsqueda de huecos. */
    public const STEP_MINUTES = 15;

    /** Horario por omisión si la unidad no tiene capturado el suyo (solo para proponer). */
    private const DEFAULT_OPEN = '07:00';

    private const DEFAULT_CLOSE = '20:00';

    /**
     * Salas activas de la unidad que hacen todos los estudios pedidos.
     *
     * @param  list<int>  $studyTypeIds
     * @return Collection<int, Equipment>
     */
    public function rooms(int $branchId, array $studyTypeIds): Collection
    {
        $types = StudyType::whereKey($studyTypeIds)->get(['id', 'modality_id']);
        if ($types->isEmpty()) {
            return collect();
        }

        return Equipment::active()->where('branch_id', $branchId)
            ->with(['studyTypes:study_types.id', 'modality:id,code,name'])
            ->orderBy('sort_order')->orderBy('id')->get()
            ->filter(fn (Equipment $room) => $types->every(fn (StudyType $t) => self::roomDoes($room, $t)))
            ->values();
    }

    public static function roomDoes(Equipment $room, StudyType $type): bool
    {
        $associated = $room->relationLoaded('studyTypes') ? $room->studyTypes : $room->studyTypes()->get(['study_types.id']);

        return $associated->isNotEmpty()
            ? $associated->contains('id', $type->id)
            : $room->modality_id !== null && (int) $room->modality_id === (int) $type->modality_id;
    }

    /** Duración propuesta en minutos (suma de las duraciones capturadas, 30 si ninguna). */
    public function duration(array $studyTypeIds): int
    {
        $start = CarbonImmutable::now();

        return (int) $start->diffInMinutes(AgendaSlotGuard::proposedEnd($start, $studyTypeIds));
    }

    /**
     * Huecos libres de cada sala en un día.
     *
     * @return list<array{equipment_id: int, title: string, modality: ?string, associated: bool, slots: list<array{start: string, end: string}>}>
     */
    public function availability(int $branchId, array $studyTypeIds, CarbonInterface $day, ?int $minutes = null): array
    {
        $minutes ??= $this->duration($studyTypeIds);
        $hours = BranchHour::where('branch_id', $branchId)->get()->keyBy('weekday');

        return $this->rooms($branchId, $studyTypeIds)->map(fn (Equipment $room) => [
            'equipment_id' => $room->id,
            'title' => $room->code ?: $room->name,
            'modality' => $room->modality?->code,
            'associated' => $room->studyTypes->isNotEmpty(),
            'slots' => $this->freeSlots($branchId, $room, CarbonImmutable::parse($day)->startOfDay(), $minutes, $hours),
        ])->values()->all();
    }

    /**
     * Siguiente cita disponible desde `$from` (cédula 93): el hueco más temprano en cualquier sala que haga
     * los estudios (o en la sala pedida), dentro de `$days` días.
     *
     * @return array{equipment_id: int, title: string, start: string, end: string}|null
     */
    public function next(int $branchId, array $studyTypeIds, CarbonInterface $from, ?int $equipmentId = null, int $days = 60): ?array
    {
        $minutes = $this->duration($studyTypeIds);
        $rooms = $this->rooms($branchId, $studyTypeIds)
            ->when($equipmentId, fn ($c) => $c->where('id', $equipmentId)->values());
        if ($rooms->isEmpty()) {
            return null;
        }
        $hours = BranchHour::where('branch_id', $branchId)->get()->keyBy('weekday');
        $from = CarbonImmutable::parse($from);
        // Se propone a partir del siguiente múltiplo del paso, nunca en el pasado.
        $from = $from->setTime($from->hour, (int) (ceil($from->minute / self::STEP_MINUTES) * self::STEP_MINUTES));

        for ($d = 0; $d < $days; $d++) {
            $day = $from->startOfDay()->addDays($d);
            $best = null;
            foreach ($rooms as $room) {
                $slot = collect($this->freeSlots($branchId, $room, $day, $minutes, $hours))
                    ->first(fn ($s) => CarbonImmutable::parse($s['start'])->gte($from));
                if ($slot && (! $best || $slot['start'] < $best['start'])) {
                    $best = ['equipment_id' => $room->id, 'title' => $room->code ?: $room->name, ...$slot];
                }
            }
            if ($best) {
                return $best;
            }
        }

        return null;
    }

    /** @return list<array{start: string, end: string}> */
    private function freeSlots(int $branchId, Equipment $room, CarbonImmutable $day, int $minutes, Collection $hours): array
    {
        if ($hours->isNotEmpty()) {
            $h = $hours->get($day->dayOfWeekIso);
            if (! $h) {
                return [];
            }
            [$open, $close] = [$h->opensHm(), $h->closesHm()];
        } else {
            [$open, $close] = [self::DEFAULT_OPEN, self::DEFAULT_CLOSE];
        }
        $dayStart = $day->setTimeFromTimeString($open);
        $dayEnd = $day->setTimeFromTimeString($close);

        $blocks = AgendaBlock::where('branch_id', $branchId)
            ->overlapping($dayStart, $dayEnd)
            ->where(fn ($q) => $q->whereNull('equipment_id')->orWhere('equipment_id', $room->id))
            ->get(['starts_at', 'ends_at']);
        $busy = Study::where('equipment_id', $room->id)
            ->where('status', '!=', StudyStatus::CANCELADO->value)
            ->whereNull('deferred_at')
            ->where('study_date', '<', $dayEnd)
            ->where('study_date', '>', $dayStart->subHours(12))
            ->get(['study_date', 'scheduled_end'])
            ->map(fn (Study $s) => [$s->study_date, $s->scheduled_end ?? $s->study_date->copy()->addMinutes(AgendaSlotGuard::DEFAULT_MINUTES)]);
        $capacity = max(1, (int) $room->capacity);
        $now = CarbonImmutable::now();

        $slots = [];
        for ($start = $dayStart; $start->addMinutes($minutes)->lte($dayEnd); $start = $start->addMinutes(self::STEP_MINUTES)) {
            $end = $start->addMinutes($minutes);
            if ($start->lt($now)) {
                continue;
            }
            if ($blocks->contains(fn ($b) => $b->starts_at < $end && $b->ends_at > $start)) {
                continue;
            }
            if ($busy->filter(fn ($r) => $r[0] < $end && $r[1] > $start)->count() >= $capacity) {
                continue;
            }
            $slots[] = ['start' => $start->toIso8601String(), 'end' => $end->toIso8601String()];
        }

        return $slots;
    }
}
