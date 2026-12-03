<?php

namespace App\Domain\Hemodialysis;

use App\Enums\StudyStatus;
use App\Models\DialysisSchedule;
use App\Models\HemodialysisNote;
use App\Models\Study;
use App\Support\Hemodialysis;
use Carbon\Carbon;

/**
 * Historial de hemodiálisis de un paciente para el expediente y la nota de sesión: las sesiones
 * agendadas en el módulo y las registradas fuera de él (estudios con un tipo de sesión y su nota
 * como interpretación, a veces en HTML), en una sola lista y sin pintar HTML.
 */
class DialysisHistory
{
    public function forPatient(int $patientId, int $limit = 200, ?int $exceptStudyId = null): array
    {
        $studies = Study::query()
            ->where('patient_id', $patientId)
            ->when($exceptStudyId, fn ($q) => $q->where('id', '!=', $exceptStudyId))
            // Historial = lo que ya ocurrió (hasta hoy); lo agendado se ve en el tablero.
            ->where('study_date', '<=', today()->endOfDay())
            ->dialysisSessions()
            ->with([
                'studyTypes:id,name',
                'payer:id,name',
                'dialysisSession.station:id,name',
                'currentHemodialysisNote',
                'interpretations' => fn ($q) => $q->where('is_current', true)->orderBy('id'),
            ])
            ->orderByDesc('study_date')
            ->limit($limit)
            ->get();

        $lastClosed = $studies->first(fn (Study $s) => $s->currentHemodialysisNote?->isNurseSigned());
        $sessions = fn () => Study::query()->where('patient_id', $patientId)->dialysisSessions()
            ->where('status', '!=', StudyStatus::CANCELADO->value);

        return [
            'sessions' => $studies->map(fn (Study $s) => $this->row($s))->values()->all(),
            'summary' => [
                // Realizadas = con nota cerrada, sin importar la fecha (una cerrada con fecha futura cuenta).
                'total' => $sessions()->where(fn ($q) => self::closedScope($q))->count(),
                'last_date' => $studies->first(fn ($s) => $s->status !== StudyStatus::CANCELADO)?->study_date?->toIso8601String(),
                // Próxima = la siguiente desde hoy que no esté cerrada ni cancelada (BX).
                'next_date' => ($next = $sessions()
                    ->where('study_date', '>=', today()->startOfDay())
                    ->whereNot(fn ($q) => self::closedScope($q))
                    ->min('study_date')) ? Carbon::parse($next)->toIso8601String() : null,
                'dry_weight_kg' => $lastClosed?->currentHemodialysisNote->dry_weight_kg,
                'access' => HemodialysisNote::ACCESS_TYPES[$lastClosed?->currentHemodialysisNote->access_type ?? ''] ?? null,
                'access_site' => $lastClosed?->currentHemodialysisNote->access_site,
                'schedules' => DialysisSchedule::where('patient_id', $patientId)
                    ->whereNull('ended_at')
                    ->whereDate('ends_on', '>=', today()->toDateString())
                    ->with('station:id,name')
                    ->orderBy('starts_on')
                    ->get()
                    ->map(fn (DialysisSchedule $sc) => [
                        'id' => $sc->id,
                        'label' => $sc->label(),
                        'station' => $sc->station?->name,
                        'until' => $sc->ends_on->toDateString(),
                    ])->values()->all(),
            ],
        ];
    }

    /**
     * Sesión con nota cerrada: la del módulo firmada por el médico, o la registrada fuera del módulo
     * (sin nota del módulo) con su nota aprobada allá.
     */
    private static function closedScope($query): void
    {
        $query->whereHas('currentHemodialysisNote', fn ($n) => $n->whereNotNull('physician_signed_at'))
            ->orWhere(fn ($legacy) => $legacy->whereDoesntHave('hemodialysisNotes')
                ->whereHas('interpretations', fn ($i) => $i->where('is_current', true)->approved()));
    }

    private function row(Study $s): array
    {
        $note = $s->currentHemodialysisNote;
        $legacy = $note ? '' : $s->interpretations
            ->map(fn ($i) => Hemodialysis::legacyText($i->text))
            ->filter()
            ->implode("\n\n");
        $session = $s->dialysisSession;

        return [
            'study_id' => $s->id,
            'date' => $s->study_date?->toIso8601String(),
            'shift' => $session ? Hemodialysis::shiftLabel($session->shift) : null,
            'station' => $session?->station?->name,
            'types' => $s->studyTypes->pluck('name')->implode(', '),
            'payer' => $s->payer?->name,
            'status' => $s->status?->value,
            'status_label' => $s->status?->label(),
            'cancelled' => $s->status === StudyStatus::CANCELADO,
            // anterior = registrada fuera del módulo (sin datos de agenda del módulo).
            'source' => $session ? 'modulo' : 'anterior',
            'note_state' => $note?->state() ?? ($legacy !== '' ? 'anterior' : null),
            'note_label' => HemodialysisNote::stateLabel($note?->state() ?? ($legacy !== '' ? 'anterior' : null)),
            'summary' => $note ? $this->summary($note) : null,
            'legacy_excerpt' => $legacy !== '' ? mb_strimwidth($legacy, 0, 600, '…') : null,
        ];
    }

    /** «Peso 72.40 → 70.10 kg · UF 2300 ml · TA 150/90 → 130/80 · 240 min». */
    private function summary(HemodialysisNote $n): string
    {
        $parts = [];
        if ($n->pre_weight_kg !== null || $n->post_weight_kg !== null) {
            $parts[] = 'Peso '.($n->pre_weight_kg ?? '—').' → '.($n->post_weight_kg ?? '—').' kg';
        }
        if ($n->uf_real_ml !== null) {
            $parts[] = "UF {$n->uf_real_ml} ml";
        }
        if ($n->pre_bp_sys !== null || $n->post_bp_sys !== null) {
            $parts[] = 'TA '.($n->pre_bp_sys ? "{$n->pre_bp_sys}/{$n->pre_bp_dia}" : '—').' → '.($n->post_bp_sys ? "{$n->post_bp_sys}/{$n->post_bp_dia}" : '—');
        }
        if ($n->actual_minutes !== null) {
            $parts[] = "{$n->actual_minutes} min";
        }
        if (! empty($n->incidents)) {
            $parts[] = 'Incidencias: '.implode(', ', array_map(fn ($k) => HemodialysisNote::INCIDENTS[$k] ?? $k, $n->incidents));
        }

        return implode(' · ', $parts);
    }
}
