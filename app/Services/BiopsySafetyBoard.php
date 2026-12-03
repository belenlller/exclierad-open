<?php

namespace App\Services;

use App\Enums\BiopsyStage;
use App\Enums\StudyStatus;
use App\Models\BiopsyProcedure;
use App\Models\RadpathCorrelation;
use App\Models\Study;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Tablero de SEGURIDAD de biopsias: lo que se pierde si nadie lo mira.
 *
 *  - Resultados perdidos: muestras enviadas hace más de N días sin resultado vigente.
 *  - Discordantes / no diagnósticas sin acción: la correlación exige rebiopsia o revisión y
 *    nadie la ha cumplido.
 *  - Seguimientos vencidos: la fecha de la recomendación pasó y no se ha cumplido.
 *  - Pacientes sin notificar: correlación firmada sin notificación al paciente.
 *  - Tiempo de la biopsia al resultado (promedio, mediana y por laboratorio).
 *
 * Todo se calcula desde los registros (nada cacheado) y respeta el alcance por unidad.
 */
class BiopsySafetyBoard
{
    /** Días sin resultado tras el envío para considerar una muestra "perdida". */
    public const DEFAULT_OVERDUE_DAYS = 10;

    /** Ventana del indicador de tiempo biopsia → resultado. */
    public const TURNAROUND_WINDOW_DAYS = 180;

    public function build(?int $branchId, int $overdueDays, ?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $today = $now->copy()->startOfDay();

        $lost = $this->lostResults($branchId, $overdueDays, $now);
        $discordant = $this->discordantWithoutAction($branchId);
        $overdue = $this->overdueFollowUps($branchId, $today);
        $unnotified = $this->unnotified($branchId);

        return [
            'overdue_days' => $overdueDays,
            'indicators' => [
                'lost_results' => ['count' => $lost->count(), 'rows' => $lost->values()->all()],
                'discordant_no_action' => ['count' => $discordant->count(), 'rows' => $discordant->values()->all()],
                'overdue_followups' => ['count' => $overdue->count(), 'rows' => $overdue->values()->all()],
                'unnotified' => ['count' => $unnotified->count(), 'rows' => $unnotified->values()->all()],
            ],
            'turnaround' => $this->turnaround($branchId, $now),
            'stages' => $this->stageCounts($branchId, $now),
        ];
    }

    /** Alertas de un caso (para la lista de trabajo). Mismas reglas que los indicadores. */
    public static function alertsFor(BiopsyProcedure $p, int $overdueDays, ?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $p->loadMissing(['shipments', 'specimens', 'currentResult', 'currentCorrelation']);
        $alerts = [];

        // Solo cuentan los envíos con alguna muestra vigente (una anulada no espera resultado).
        $liveShipments = $p->specimens->whereNull('voided_at')->pluck('pathology_shipment_id')->filter()->unique();
        $firstSent = $p->shipments->whereIn('id', $liveShipments)->min('sent_at');
        if (! $p->currentResult && $firstSent && Carbon::parse($firstSent)->lte($now->copy()->subDays($overdueDays))) {
            $alerts[] = ['key' => 'lost', 'label' => 'Sin resultado '.(int) Carbon::parse($firstSent)->diffInDays($now).' días'];
        }

        $c = $p->currentCorrelation;
        if ($c && ! $p->recommendation_done_at) {
            if (in_array($c->concordance, RadpathCorrelation::NEEDS_ACTION, true)) {
                $alerts[] = ['key' => 'discordant', 'label' => RadpathCorrelation::CONCORDANCE[$c->concordance].' sin acción'];
            }
            if ($c->recommendation !== 'alta' && $c->follow_up_due_on && $c->follow_up_due_on->lt($now->copy()->startOfDay())) {
                $alerts[] = ['key' => 'followup', 'label' => 'Seguimiento vencido'];
            }
        }

        return $alerts;
    }

    // ── Indicadores ──────────────────────────────────────────────────────────

    /** Casos del alcance cuyo estudio no está cancelado. */
    private function scoped(?int $branchId): Builder
    {
        return BiopsyProcedure::query()->whereHas('study', function ($q) use ($branchId) {
            $q->where('status', '!=', StudyStatus::CANCELADO->value);
            if ($branchId) {
                $q->where('branch_id', $branchId);
            }
        });
    }

    private function lostResults(?int $branchId, int $days, Carbon $now): Collection
    {
        $cutoff = $now->copy()->subDays($days);

        // Envío vencido con al menos una muestra VIGENTE (las anuladas no esperan resultado).
        $overdueShipment = fn ($q) => $q->where('sent_at', '<=', $cutoff)
            ->whereHas('specimens', fn ($s) => $s->whereNull('voided_at'));

        return $this->scoped($branchId)
            ->whereHas('shipments', $overdueShipment)
            ->whereDoesntHave('results', fn ($q) => $q->where('is_current', true))
            ->with(['study.patient', 'study.studyTypes', 'shipments' => $overdueShipment, 'shipments.lab'])
            ->get()
            ->map(function (BiopsyProcedure $p) use ($now) {
                $first = $p->shipments->sortBy('sent_at')->first();

                return $this->row($p) + [
                    'sent_at' => $first->sent_at->toDateString(),
                    'days' => (int) $first->sent_at->diffInDays($now),
                    'lab' => $first->lab?->name,
                    'received' => $first->received_at !== null,
                ];
            })
            ->sortByDesc('days');
    }

    private function discordantWithoutAction(?int $branchId): Collection
    {
        return $this->scoped($branchId)
            ->whereNull('recommendation_done_at')
            ->whereHas('correlations', fn ($q) => $q->where('is_current', true)
                ->whereIn('concordance', RadpathCorrelation::NEEDS_ACTION))
            ->with(['study.patient', 'study.studyTypes', 'currentCorrelation'])
            ->get()
            ->map(fn (BiopsyProcedure $p) => $this->row($p) + [
                'concordance' => RadpathCorrelation::CONCORDANCE[$p->currentCorrelation->concordance],
                'recommendation' => RadpathCorrelation::RECOMMENDATIONS[$p->currentCorrelation->recommendation] ?? $p->currentCorrelation->recommendation,
                'signed_at' => $p->currentCorrelation->signed_at->toDateString(),
                'due_on' => $p->currentCorrelation->follow_up_due_on?->toDateString(),
            ]);
    }

    private function overdueFollowUps(?int $branchId, Carbon $today): Collection
    {
        return $this->scoped($branchId)
            ->whereNull('recommendation_done_at')
            ->whereHas('correlations', fn ($q) => $q->where('is_current', true)
                ->where('recommendation', '!=', 'alta')
                ->whereNotNull('follow_up_due_on')
                ->whereDate('follow_up_due_on', '<', $today->toDateString()))
            ->with(['study.patient', 'study.studyTypes', 'currentCorrelation'])
            ->get()
            ->map(fn (BiopsyProcedure $p) => $this->row($p) + [
                'recommendation' => RadpathCorrelation::RECOMMENDATIONS[$p->currentCorrelation->recommendation] ?? $p->currentCorrelation->recommendation,
                'due_on' => $p->currentCorrelation->follow_up_due_on->toDateString(),
                'days_overdue' => (int) $p->currentCorrelation->follow_up_due_on->diffInDays($today),
            ])
            ->sortByDesc('days_overdue');
    }

    private function unnotified(?int $branchId): Collection
    {
        return $this->scoped($branchId)
            ->whereNull('patient_notified_at')
            ->whereHas('correlations', fn ($q) => $q->where('is_current', true))
            ->with(['study.patient', 'study.studyTypes', 'currentCorrelation'])
            ->get()
            ->map(fn (BiopsyProcedure $p) => $this->row($p) + [
                'signed_at' => $p->currentCorrelation->signed_at->toDateString(),
                'concordance' => RadpathCorrelation::CONCORDANCE[$p->currentCorrelation->concordance],
            ]);
    }

    /** Tiempo de la toma al PRIMER resultado (versión 1), en días, de la ventana reciente. */
    private function turnaround(?int $branchId, Carbon $now): array
    {
        $from = $now->copy()->subDays(self::TURNAROUND_WINDOW_DAYS);

        $cases = $this->scoped($branchId)
            ->whereNotNull('performed_at')
            ->whereHas('results', fn ($q) => $q->where('version', 1)->where('received_at', '>=', $from))
            ->with(['results' => fn ($q) => $q->where('version', 1), 'results.shipment.lab', 'shipments.lab'])
            ->get()
            ->map(function (BiopsyProcedure $p) {
                $first = $p->results->first();
                $lab = $first->shipment?->lab?->name ?? $p->shipments->first()?->lab?->name ?? 'Sin laboratorio';

                return ['days' => round($p->performed_at->diffInHours($first->received_at) / 24, 1), 'lab' => $lab];
            });

        $byLab = $cases->groupBy('lab')->map(fn ($g, $lab) => [
            'lab' => $lab,
            'count' => $g->count(),
            'avg_days' => round($g->avg('days'), 1),
            'median_days' => $this->median($g->pluck('days')),
        ])->sortBy('lab')->values()->all();

        return [
            'window_days' => self::TURNAROUND_WINDOW_DAYS,
            'count' => $cases->count(),
            'avg_days' => $cases->isEmpty() ? null : round($cases->avg('days'), 1),
            'median_days' => $this->median($cases->pluck('days')),
            'max_days' => $cases->isEmpty() ? null : $cases->max('days'),
            'by_lab' => $byLab,
        ];
    }

    /** Casos por etapa (estudios intervencionistas del último año, incluidos los aún sin caso). */
    private function stageCounts(?int $branchId, Carbon $now): array
    {
        $studies = Study::interventional()
            ->where('study_date', '>=', $now->copy()->subYear())
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->with(['biopsyProcedure.study.surgicalChecklist', 'biopsyProcedure.specimens',
                'biopsyProcedure.currentResult', 'biopsyProcedure.currentCorrelation'])
            ->get();

        $counts = $studies->countBy(fn (Study $s) => BiopsyProcedure::stageForStudy($s)->value);

        return array_map(fn (BiopsyStage $s) => [
            'value' => $s->value,
            'label' => $s->label(),
            'tone' => $s->tone(),
            'responsible' => $s->responsible(),
            'count' => (int) ($counts[$s->value] ?? 0),
        ], BiopsyStage::cases());
    }

    // ── Utilidades ───────────────────────────────────────────────────────────

    private function row(BiopsyProcedure $p): array
    {
        $patient = $p->study->patient;

        return [
            'study_id' => $p->study_id,
            'folio' => $p->folio,
            'patient' => trim("{$patient?->first_name} {$patient?->paternal_last_name} {$patient?->maternal_last_name}"),
            'procedure' => $p->study->studyTypes->firstWhere('is_interventional', true)?->name
                ?? $p->study->studyTypes->first()?->name,
        ];
    }

    private function median(Collection $values): ?float
    {
        $sorted = $values->sort()->values();
        $n = $sorted->count();
        if ($n === 0) {
            return null;
        }

        return $n % 2 ? (float) $sorted[intdiv($n, 2)] : round(($sorted[$n / 2 - 1] + $sorted[$n / 2]) / 2, 1);
    }
}
