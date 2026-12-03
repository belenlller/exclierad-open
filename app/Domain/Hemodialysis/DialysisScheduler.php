<?php

namespace App\Domain\Hemodialysis;

use App\Enums\StudyStatus;
use App\Models\DialysisSchedule;
use App\Models\DialysisSession;
use App\Models\DialysisStation;
use App\Models\Study;
use App\Models\User;
use App\Services\StudyCostService;
use App\Support\Hemodialysis;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Agenda de hemodiálisis por turnos: genera las sesiones de un esquema, agenda sesiones sueltas, y
 * mueve o cancela una sesión sin tocar el resto de la serie.
 *
 * Cada sesión es un estudio AGENDADO con su costo por convenio (StudyCostService, server-side), así
 * que la lista de trabajo, el cobro y los reportes la ven como a cualquier otro estudio.
 *
 * Reglas de cupo (sesiones no canceladas): un puesto atiende a un paciente por turno, y un paciente
 * tiene a lo más una sesión por día. Un choque rechaza la operación completa: nada se genera a medias.
 */
class DialysisScheduler
{
    /** Cuántas fechas en choque se nombran en el mensaje. */
    private const CONFLICTS_SHOWN = 5;

    public function __construct(private readonly StudyCostService $costs) {}

    /** Fechas del periodo que caen en los días de la semana del esquema (ISO 1..7). */
    public function occurrences(Carbon $from, Carbon $to, array $weekdays): array
    {
        $days = array_map('intval', $weekdays);
        $dates = [];
        foreach (CarbonPeriod::create($from->copy()->startOfDay(), $to->copy()->startOfDay()) as $day) {
            if (in_array($day->dayOfWeekIso, $days, true)) {
                $dates[] = $day->toDateString();
            }
        }

        return $dates;
    }

    /**
     * Crea el esquema y todas sus sesiones en una transacción.
     *
     * @param  array{patient_id:int, branch_id:int, station_id:?int, study_type_id:int, payer_id:int,
     *               physician_id:?int, shift:int, weekdays:array, starts_on:string, ends_on:string, notes:?string}  $data
     */
    public function createSchedule(array $data, User $by): DialysisSchedule
    {
        $dates = $this->occurrences(Carbon::parse($data['starts_on']), Carbon::parse($data['ends_on']), $data['weekdays']);
        if ($dates === []) {
            throw ValidationException::withMessages(['weekdays' => 'El periodo no incluye ninguno de los días elegidos.']);
        }

        return DB::transaction(function () use ($data, $dates, $by) {
            $this->lockStation($data['station_id'] ?? null);
            $this->assertFree($dates, (int) $data['shift'], $data['station_id'] ?? null, (int) $data['patient_id']);

            $weekdays = array_values(array_unique(array_map('intval', $data['weekdays'])));
            sort($weekdays);

            $schedule = DialysisSchedule::create([
                ...collect($data)->only(['patient_id', 'branch_id', 'station_id', 'study_type_id', 'payer_id',
                    'physician_id', 'shift', 'starts_on', 'ends_on', 'notes'])->all(),
                'weekdays' => $weekdays,
                'created_by' => $by->id,
            ]);

            foreach ($dates as $date) {
                $this->makeSession($schedule->only(['patient_id', 'branch_id', 'station_id', 'study_type_id',
                    'payer_id', 'physician_id', 'shift']), $date, $schedule);
            }

            return $schedule;
        });
    }

    /** Agenda una sesión suelta (sin esquema): paciente de paso o sesión extra. */
    public function createSingle(array $data, User $by): DialysisSession
    {
        return DB::transaction(function () use ($data) {
            $this->lockStation($data['station_id'] ?? null);
            $this->assertFree([$data['session_date']], (int) $data['shift'], $data['station_id'] ?? null, (int) $data['patient_id']);

            return $this->makeSession($data, $data['session_date'], null);
        });
    }

    /**
     * Mueve UNA sesión (fecha, turno o puesto). La serie no se toca: la sesión conserva su esquema y
     * su series_date, y queda marcada como movida.
     */
    public function move(DialysisSession $session, string $date, int $shift, ?int $stationId, ?string $reason, User $by): DialysisSession
    {
        $study = $session->study;
        if (! in_array($study->status, [StudyStatus::AGENDADO, StudyStatus::EN_ESPERA], true)) {
            throw ValidationException::withMessages(['session' => 'Solo se mueve una sesión que no ha empezado (estado Agendado).']);
        }

        return DB::transaction(function () use ($session, $study, $date, $shift, $stationId, $reason, $by) {
            $this->lockStation($stationId);
            $this->assertFree([$date], $shift, $stationId, (int) $study->patient_id, $session->id);

            [$start, $end] = Hemodialysis::shiftWindow($date, $shift);
            $study->update(['study_date' => $start, 'scheduled_end' => $end]);
            $session->update([
                'session_date' => $date,
                'shift' => $shift,
                'station_id' => $stationId,
                'moved_at' => now(),
                'moved_by' => $by->id,
                'move_reason' => $reason,
            ]);

            return $session;
        });
    }

    /** Cancela UNA sesión con motivo. El resto de la serie sigue igual y el cupo se libera. */
    public function cancel(DialysisSession $session, string $reason, User $by): void
    {
        $study = $session->study;
        if (! $study->status->canTransitionTo(StudyStatus::CANCELADO)) {
            throw ValidationException::withMessages(['session' => 'Esta sesión ya no se puede cancelar (estado '.$study->status->label().').']);
        }
        if ($study->currentHemodialysisNote?->isNurseSigned()) {
            throw ValidationException::withMessages(['session' => 'La sesión ya tiene nota firmada: se realizó y no se cancela.']);
        }

        $study->update([
            'status' => StudyStatus::CANCELADO,
            'cancel_reason' => $reason,
            'cancelled_at' => now(),
            'cancelled_by' => $by->id,
        ]);
    }

    /**
     * Termina un esquema a partir de una fecha: cancela sus sesiones pendientes (Agendado) desde ese
     * día y acorta el periodo. Las sesiones ya dadas o en curso no se tocan.
     *
     * @return int sesiones canceladas
     */
    public function endSchedule(DialysisSchedule $schedule, Carbon $from, string $reason, User $by): int
    {
        if ($schedule->ended_at) {
            throw ValidationException::withMessages(['schedule' => 'El esquema ya está terminado.']);
        }

        return DB::transaction(function () use ($schedule, $from, $reason, $by) {
            $pending = Study::query()
                ->whereIn('id', $schedule->sessions()->whereDate('session_date', '>=', $from->toDateString())->select('study_id'))
                ->whereIn('status', [StudyStatus::AGENDADO->value, StudyStatus::EN_ESPERA->value])
                ->lockForUpdate()
                ->get();

            foreach ($pending as $study) {
                $study->update([
                    'status' => StudyStatus::CANCELADO,
                    'cancel_reason' => "Esquema terminado: {$reason}",
                    'cancelled_at' => now(),
                    'cancelled_by' => $by->id,
                ]);
            }

            $lastDay = $from->copy()->subDay();
            $schedule->update([
                'ends_on' => match (true) {
                    $lastDay->lt($schedule->starts_on) => $schedule->starts_on,
                    $lastDay->lt($schedule->ends_on) => $lastDay,
                    default => $schedule->ends_on,
                },
                'ended_at' => now(),
                'ended_by' => $by->id,
                'end_reason' => $reason,
            ]);

            return $pending->count();
        });
    }

    // ── Internos ──────────────────────────────────────────────────────────────────────────────

    /** Estudio AGENDADO + tipo + costo por convenio + datos de la sesión. */
    private function makeSession(array $data, string $date, ?DialysisSchedule $schedule): DialysisSession
    {
        $shift = (int) $data['shift'];
        [$start, $end] = Hemodialysis::shiftWindow($date, $shift);

        $study = Study::create([
            'patient_id' => $data['patient_id'],
            'branch_id' => $data['branch_id'],
            'payer_id' => $data['payer_id'],
            // «Médico asignado» de la sesión: el nefrólogo.
            'radiologist_id' => $data['physician_id'] ?? null,
            'study_date' => $start,
            'scheduled_end' => $end,
            'status' => StudyStatus::AGENDADO,
        ]);
        $study->studyTypes()->attach((int) $data['study_type_id']);
        $this->costs->build($study, [(int) $data['study_type_id']], (int) $data['payer_id']);

        return DialysisSession::create([
            'study_id' => $study->id,
            'dialysis_schedule_id' => $schedule?->id,
            'series_date' => $schedule ? $date : null,
            'session_date' => $date,
            'shift' => $shift,
            'station_id' => $data['station_id'] ?? null,
        ]);
    }

    /** Serializa las altas sobre un mismo puesto (MySQL; en SQLite la escritura ya es exclusiva). */
    private function lockStation(?int $stationId): void
    {
        if ($stationId) {
            DialysisStation::whereKey($stationId)->lockForUpdate()->first();
        }
    }

    /**
     * Rechaza si el puesto ya está ocupado en ese turno o si el paciente ya tiene sesión ese día
     * (sesiones no canceladas). $exceptSessionId excluye la sesión que se está moviendo.
     */
    private function assertFree(array $dates, int $shift, ?int $stationId, int $patientId, ?int $exceptSessionId = null): void
    {
        $base = fn () => DialysisSession::query()
            ->join('studies', 'studies.id', '=', 'dialysis_sessions.study_id')
            ->join('patients', 'patients.id', '=', 'studies.patient_id')
            ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
            ->when($exceptSessionId, fn ($q) => $q->where('dialysis_sessions.id', '!=', $exceptSessionId));

        $errors = [];
        foreach (array_chunk($dates, 200) as $chunk) {
            if ($stationId) {
                $taken = $base()->where('dialysis_sessions.station_id', $stationId)
                    ->where('dialysis_sessions.shift', $shift)
                    ->whereIn('dialysis_sessions.session_date', $chunk)
                    ->orderBy('dialysis_sessions.session_date')
                    ->get(['dialysis_sessions.session_date', 'patients.first_name', 'patients.paternal_last_name']);
                foreach ($taken as $row) {
                    $errors['station_id'][] = Carbon::parse($row->session_date)->format('d/m/Y').' ('.trim("{$row->first_name} {$row->paternal_last_name}").')';
                }
            }

            $own = $base()->where('studies.patient_id', $patientId)
                ->whereIn('dialysis_sessions.session_date', $chunk)
                ->orderBy('dialysis_sessions.session_date')
                ->pluck('dialysis_sessions.session_date');
            foreach ($own as $d) {
                $errors['patient_id'][] = Carbon::parse($d)->format('d/m/Y');
            }
        }

        $messages = [];
        if (! empty($errors['station_id'])) {
            $messages['station_id'] = 'El puesto ya está ocupado en ese turno: '.$this->list($errors['station_id']).'.';
        }
        if (! empty($errors['patient_id'])) {
            $messages['patient_id'] = 'El paciente ya tiene sesión ese día: '.$this->list(array_unique($errors['patient_id'])).'.';
        }
        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }

    private function list(array $items): string
    {
        $items = array_values($items);
        $shown = array_slice($items, 0, self::CONFLICTS_SHOWN);
        $more = count($items) - count($shown);

        return implode(', ', $shown).($more > 0 ? " y {$more} más" : '');
    }
}
