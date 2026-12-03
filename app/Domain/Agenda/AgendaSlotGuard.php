<?php

namespace App\Domain\Agenda;

use App\Enums\StudyStatus;
use App\Models\AgendaBlock;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Equipment;
use App\Models\Study;
use App\Models\StudyType;
use Carbon\CarbonInterface;

/**
 * Reglas de un hueco de agenda, en el orden en que se le explican a recepción:
 *
 *  1. **Horario de la unidad** (`branch_hours`): si la unidad lo tiene capturado, la cita cabe en el
 *     horario de ese día; un día sin fila es un día que no atiende. Sin horario capturado no se valida.
 *  0. **Días festivos** (`agenda_holidays`, matriz 2, renglón 54): ese día no se agenda.
 *  2. **Bloqueos** (`agenda_blocks`): un bloqueo de toda la unidad, del equipo elegido o de su modalidad
 *     (matriz 2, renglón 54) aparta el rango.
 *  3. **Capacidad del equipo** (`equipment.capacity`): citas no canceladas que se empalman con el rango
 *     en ese equipo. Una cita sin equipo no ocupa capacidad (los estudios viejos no traen equipo).
 *
 * Llamar dentro de la transacción del alta: `occupy()` bloquea la fila del equipo para que dos altas
 * simultáneas no ocupen el mismo lugar.
 */
class AgendaSlotGuard
{
    /** Ventana hacia atrás para buscar citas que empiezan antes y siguen en curso. */
    private const LOOKBACK_HOURS = 12;

    /** Duración por omisión de una cita sin fin ni duración de estudio. */
    public const DEFAULT_MINUTES = 30;

    /**
     * Fin propuesto: inicio + suma de las duraciones capturadas de los estudios; 30 min si ninguno la tiene.
     *
     * @param  list<int>  $studyTypeIds
     */
    public static function proposedEnd(CarbonInterface $start, array $studyTypeIds): CarbonInterface
    {
        $minutes = (int) StudyType::whereKey($studyTypeIds)->sum('duration_minutes');

        return $start->copy()->addMinutes($minutes > 0 ? $minutes : self::DEFAULT_MINUTES);
    }

    /**
     * @param  int|null  $ignoreStudyId  la cita que se mueve (no cuenta contra sí misma)
     * @return array<string, string> errores por campo; vacío si el hueco es válido
     */
    public function check(int $branchId, ?int $equipmentId, CarbonInterface $start, CarbonInterface $end, ?int $ignoreStudyId = null): array
    {
        // Matriz 2, renglón 54: día festivo de la instalación o de la unidad.
        if ($error = $this->holiday($branchId, $start)) {
            return ['study_date' => $error];
        }
        if ($error = $this->outsideHours($branchId, $start, $end)) {
            return ['study_date' => $error];
        }
        if ($error = $this->blocked($branchId, $equipmentId, $start, $end)) {
            return ['study_date' => $error];
        }
        if ($equipmentId !== null && ($error = $this->full($equipmentId, $start, $end, $ignoreStudyId))) {
            return ['equipment_id' => $error];
        }

        return [];
    }

    private function holiday(int $branchId, CarbonInterface $start): ?string
    {
        $holiday = \App\Models\AgendaHoliday::whereDate('date', $start->toDateString())
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branchId))->first();

        return $holiday ? "El {$start->format('d-m-Y')} es día festivo ({$holiday->name}): no se agenda." : null;
    }

    private function outsideHours(int $branchId, CarbonInterface $start, CarbonInterface $end): ?string
    {
        $hours = BranchHour::where('branch_id', $branchId)->get()->keyBy('weekday');
        if ($hours->isEmpty()) {
            return null;
        }

        $day = $hours->get($start->dayOfWeekIso);
        $branch = Branch::find($branchId, ['id', 'name', 'short_name']);
        $name = $branch?->displayShortName() ?? 'la unidad';
        if (! $day) {
            return "{$name} no atiende los ".BranchHour::WEEKDAYS[$start->dayOfWeekIso].'.';
        }

        $fits = $start->isSameDay($end)
            && $start->format('H:i') >= $day->opensHm()
            && $end->format('H:i') <= $day->closesHm();

        return $fits ? null : "Fuera del horario de {$name}: ".BranchHour::WEEKDAYS[$start->dayOfWeekIso]
            ." de {$day->opensHm()} a {$day->closesHm()}.";
    }

    private function blocked(int $branchId, ?int $equipmentId, CarbonInterface $start, CarbonInterface $end): ?string
    {
        $block = AgendaBlock::where('branch_id', $branchId)
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            // Toda la unidad (sin equipo ni modalidad), el equipo elegido o su modalidad (matriz 2, renglón 54).
            ->where(fn ($q) => $q->where(fn ($w) => $w->whereNull('equipment_id')->whereNull('modality_id'))
                ->when($equipmentId, fn ($w) => $w->orWhere('equipment_id', $equipmentId)
                    ->orWhereIn('modality_id', Equipment::whereKey($equipmentId)->whereNotNull('modality_id')->pluck('modality_id'))))
            ->orderBy('starts_at')
            ->first();

        return $block ? 'Ese horario está reservado'.($block->reason ? ": {$block->reason}" : '').'.' : null;
    }

    private function full(int $equipmentId, CarbonInterface $start, CarbonInterface $end, ?int $ignoreStudyId = null): ?string
    {
        $equipment = Equipment::whereKey($equipmentId)->lockForUpdate()->first(['id', 'name', 'code', 'capacity']);
        if (! $equipment) {
            return null;
        }

        $busy = Study::where('equipment_id', $equipmentId)
            ->where('status', '!=', StudyStatus::CANCELADO->value)
            // Una cita diferida no ocupa su horario mientras espera fecha nueva.
            ->whereNull('deferred_at')
            ->when($ignoreStudyId, fn ($q) => $q->whereKeyNot($ignoreStudyId))
            ->where('study_date', '<', $end)
            ->where('study_date', '>', $start->copy()->subHours(self::LOOKBACK_HOURS))
            ->get(['id', 'study_date', 'scheduled_end'])
            ->filter(fn (Study $s) => ($s->scheduled_end ?? $s->study_date->copy()->addMinutes(self::DEFAULT_MINUTES)) > $start)
            ->count();

        $capacity = max(1, (int) $equipment->capacity);

        return $busy >= $capacity
            ? 'El equipo '.($equipment->code ?: $equipment->name).' ya está ocupado en ese horario'
                .($capacity > 1 ? " (capacidad {$capacity})" : '').'.'
            : null;
    }
}
