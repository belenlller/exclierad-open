<?php

namespace App\Services;

use App\Enums\StudyStatus;
use App\Models\Branch;
use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Study;
use App\Models\StudyCost;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

/**
 * Calcula el DATO de cada widget del tablero (ver App\Support\DashboardWidgets). Solo computa los
 * widgets que el usuario tiene activos, con scoping por unidad. Cada widget está envuelto en un guard:
 * si su query falla, devuelve un valor neutro en vez de romper el tablero.
 */
class DashboardWidgetService
{
    private const PENDIENTE_INTERP = [
        1, 7, 9, 10, 2, // EN_PROCESO, EN_ESPERA, EN_REVISION, REVISADO, GENERADO
    ];

    public function __construct(
        private ?int $branchId = null,
        private ?string $startDate = null,
        private ?string $endDate = null,
        private ?int $userId = null,
    ) {}

    /** @return array<string,mixed> data por key */
    public function compute(array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            try {
                $out[$key] = $this->one($key);
            } catch (\Throwable $e) {
                $out[$key] = ['error' => true];
            }
        }
        return $out;
    }

    private function one(string $key): array
    {
        return match ($key) {
            // KPIs clínicos
            // Pendientes (BX-21): solo trabajo vivo (Study::trabajoVivo), sin lo creado antes de la fecha
            // de arranque. Lo histórico por periodo no se filtra.
            'pendientes_interpretar' => $this->kpi($this->pendingStudies()->count()),
            'interpretados_hoy' => $this->kpi(Interpretation::where('status', 11)->where('is_current', true)
                ->whereDate('approved_at', Carbon::today())
                ->when($this->branchId, fn ($q) => $q->whereHas('study', fn ($s) => $s->where('branch_id', $this->branchId)))->count()),
            'en_revision' => $this->kpi($this->liveStudies()->where('status', StudyStatus::EN_REVISION->value)->count()),
            'para_entrega' => $this->kpi($this->liveStudies()->whereIn('status', [StudyStatus::APROBADO->value, StudyStatus::RETRASO->value])->count()),
            'mis_asignados' => $this->kpi(Study::where(fn ($q) => $q->where('radiologist_id', $this->userId)->orWhere('technician_id', $this->userId))
                ->whereNotIn('status', [StudyStatus::CANCELADO->value, StudyStatus::ENTREGADO->value])->trabajoVivo()->count()),

            // Cuentas externas (MF-04): solo los estudios de su convenio.
            'cuenta_en_proceso' => $this->kpi($this->accountStudies()->whereIn('status', self::PENDIENTE_INTERP)
                ->trabajoVivo()->count()),
            'cuenta_aprobados_periodo' => $this->kpi($this->accountStudies()->whereHas('interpretations', fn ($q) => $q
                ->where('status', StudyStatus::APROBADO->value)->where('is_current', true)
                ->whereDate('approved_at', '>=', $this->startDate)->whereDate('approved_at', '<=', $this->endDate))->count()),
            'lista_cuenta_resultados' => ['items' => $this->listaEstudios($this->accountStudies()->whereHas('interpretations', fn ($q) => $q
                ->where('status', StudyStatus::APROBADO->value)->where('is_current', true)))],

            // KPIs caja
            'estudios_hoy' => $this->kpi(\App\Support\DayRange::on($this->scopedStudies(), 'study_date', Carbon::today())->count()),
            'recaudacion_hoy' => $this->kpi((float) $this->scopedPayments()->whereDate('created_at', Carbon::today())->sum('total'), true),
            'por_cobrar' => $this->kpi($this->porCobrar(), true),
            'citas_hoy' => $this->kpi(\App\Support\DayRange::on($this->scopedStudies()->where('status', StudyStatus::AGENDADO->value), 'study_date', Carbon::today())->count()),
            'pacientes_total' => $this->kpi(Patient::count()),

            // KPIs dirección
            'descuentos_periodo' => $this->kpi($this->descuentos(), true),
            'cancelados_periodo' => $this->kpi(Study::where('status', StudyStatus::CANCELADO->value)
                ->when($this->branchId, fn ($q) => $q->where('branch_id', $this->branchId))
                ->whereBetween('study_date', [$this->startDate, $this->endDate])->count()),
            'retrasos' => $this->kpi($this->scopedStudies(false)->trabajoVivo()->where('status', StudyStatus::RETRASO->value)->count()),

            // Inventario / docencia
            'materiales_bajo_stock' => $this->kpi($this->bajoStock()),
            'residentes_activos' => $this->kpi(DB::table('resident_profiles')->where('active', true)->count()),
            'practicas_por_calificar' => $this->kpi(Interpretation::where('kind', 'practica')->whereNull('reviewed_at')->count()),

            // Listas
            'lista_pendientes_interpretar' => ['items' => $this->listaEstudios($this->pendingStudies())],
            'lista_por_cobrar' => ['items' => $this->listaPorCobrar()],
            'lista_para_entrega' => ['items' => $this->listaEstudios($this->liveStudies()->whereIn('status', [StudyStatus::APROBADO->value, StudyStatus::RETRASO->value]))],
            'pacientes_recientes' => ['items' => Patient::vigentes()->orderByDesc('created_at')->limit(6)->get()
                ->map(fn ($p) => ['id' => $p->id, 'name' => $p->full_name, 'age' => $p->age])->all()],
            'estudios_recientes' => ['items' => $this->listaEstudios($this->scopedStudies()->orderByDesc('study_date'))],

            // Gráficas
            'estudios_dia' => ['serie' => $this->estudiosDiaSerie()],
            'ingresos_dia' => ['serie' => $this->ingresosSerie()],
            'demanda_modalidad' => ['serie' => $this->demandaModalidad()],
            'recaudacion_unidad' => ['serie' => $this->recaudacionUnidad()],
            'productividad_radiologo' => ['serie' => $this->productividad()],
            // Matriz 2, renglón 46: índice de productividad del usuario por estado de la prueba (hoy).
            'indice_productividad' => \App\Domain\Matriz2\ProductivityIndex::compute(\App\Models\User::findOrFail($this->userId), $this->branchId),

            default => ['error' => true],
        };
    }

    // ── helpers de query ──
    private function scopedStudies(bool $excludeCancel = true)
    {
        $q = Study::query();
        if ($excludeCancel) {
            $q->where('status', '!=', StudyStatus::CANCELADO->value);
        }
        if ($this->branchId) {
            $q->where('branch_id', $this->branchId);
        }
        return $q;
    }

    /** Estudios de la cuenta externa en sesión (AccountScope); para cualquier otra cuenta, ninguno. */
    private function accountStudies()
    {
        $user = $this->userId ? \App\Models\User::find($this->userId) : null;
        if (! \App\Support\AccountScope::restricted($user)) {
            return Study::query()->whereRaw('1 = 0');
        }

        // El médico referente (MF-03) ve lo que envió en cualquier sede.
        $base = \App\Support\AccountScope::ignoresBranch($user)
            ? Study::query()->where('status', '!=', StudyStatus::CANCELADO->value)
            : $this->scopedStudies();

        return \App\Support\AccountScope::apply($base, $user);
    }

    /** Estudios de la unidad que cuentan como trabajo vivo (BX-21): desde la fecha de arranque. */
    private function liveStudies()
    {
        return $this->scopedStudies()->trabajoVivo();
    }

    /** Pendientes de interpretar (estados de trabajo) que son trabajo vivo. */
    private function pendingStudies()
    {
        return $this->liveStudies()->whereIn('status', self::PENDIENTE_INTERP);
    }

    /** Lo mismo que Study::trabajoVivo para las consultas con DB::table sobre `studies`. */
    private function whereLiveStudies($query): void
    {
        if ($desde = Study::fechaArranque()) {
            $query->where('studies.created_at', '>=', $desde);
        }
    }

    private function scopedPayments()
    {
        // Caja (feat/caja): los cobros de simulacro (capacitación) no son recaudación.
        $q = Payment::query()->active()->where('is_drill', false);
        if ($this->branchId) {
            $q->where('branch_id', $this->branchId);
        }
        return $q;
    }

    private function kpi($value, bool $money = false): array
    {
        return ['value' => $value, 'money' => $money];
    }

    private function porCobrar(): float
    {
        return (float) StudyCost::whereIn('study_id', function ($query) {
            $query->select('id')->from('studies')->where('status', '!=', StudyStatus::CANCELADO->value);
            $this->whereLiveStudies($query);
            if ($this->branchId) {
                $query->where('branch_id', $this->branchId);
            }
            $query->whereBetween('study_date', [$this->startDate, $this->endDate])
                ->whereNotExists(function ($q) {
                    $q->select(DB::raw(1))->from('payment_study')
                        ->join('payments', 'payments.id', '=', 'payment_study.payment_id')
                        ->whereNull('payments.cancelled_at')
                        ->whereColumn('payment_study.study_id', 'studies.id');
                });
        })->sum('price');
    }

    private function descuentos(): float
    {
        $q = DB::table('payments')
            ->join('payment_study', 'payments.id', '=', 'payment_study.payment_id')
            ->join('studies', 'payment_study.study_id', '=', 'studies.id')
            ->whereNull('payments.cancelled_at')
            ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
            ->whereBetween('studies.study_date', [$this->startDate, $this->endDate]);
        if ($this->branchId) {
            $q->where('studies.branch_id', $this->branchId);
        }
        return (float) $q->sum('payments.discount_amount');
    }

    private function bajoStock(): int
    {
        // Suma de lotes por material vs min_quantity. Best-effort (inventario avanzado).
        try {
            return DB::table('materials')
                ->where('active', true)->whereNotNull('min_quantity')->where('min_quantity', '>', 0)
                ->whereRaw('(SELECT COALESCE(SUM(quantity),0) FROM material_lots WHERE material_lots.material_id = materials.id) < materials.min_quantity')
                ->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function listaEstudios($query): array
    {
        return $query->with(['patient:id,first_name,paternal_last_name,maternal_last_name', 'studyTypes:id,name'])
            ->orderByDesc('study_date')->limit(6)->get()
            ->map(fn ($s) => [
                'id' => $s->id,
                'patient' => Patient::lastFirst($s->patient),
                'types' => $s->studyTypes->pluck('name')->take(2)->join(', '),
                'date' => optional($s->study_date)->format('d/m/Y'),
                'status' => $s->status->value,
            ])->all();
    }

    private function listaPorCobrar(): array
    {
        $ids = DB::table('studies')->where('status', '!=', StudyStatus::CANCELADO->value)
            ->tap(fn ($q) => $this->whereLiveStudies($q))
            ->when($this->branchId, fn ($q) => $q->where('branch_id', $this->branchId))
            ->whereBetween('study_date', [$this->startDate, $this->endDate])
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('payment_study')
                    ->join('payments', 'payments.id', '=', 'payment_study.payment_id')
                    ->whereNull('payments.cancelled_at')
                    ->whereColumn('payment_study.study_id', 'studies.id');
            })->orderByDesc('study_date')->limit(6)->pluck('id');

        return Study::with(['patient:id,first_name,paternal_last_name,maternal_last_name', 'costs'])
            ->whereIn('id', $ids)->get()
            ->map(fn ($s) => [
                'id' => $s->id,
                'patient' => Patient::lastFirst($s->patient),
                'total' => (float) $s->costs->sum('price'),
                'date' => optional($s->study_date)->format('d/m/Y'),
            ])->all();
    }

    private function estudiosDiaSerie(): array
    {
        $porDia = $this->scopedStudies()
            ->whereBetween('study_date', [$this->startDate, $this->endDate])
            ->selectRaw('DATE(study_date) as dia, COUNT(*) as total')->groupBy('dia')->pluck('total', 'dia');
        $serie = [];
        foreach (CarbonPeriod::create($this->startDate, $this->endDate) as $day) {
            $k = $day->toDateString();
            $serie[] = ['date' => $k, 'count' => (int) ($porDia[$k] ?? 0)];
        }
        return $serie;
    }

    private function ingresosSerie(): array
    {
        $porDia = $this->scopedPayments()
            ->whereBetween('created_at', [$this->startDate.' 00:00:00', $this->endDate.' 23:59:59'])
            ->selectRaw('DATE(created_at) as dia, SUM(total) as monto')->groupBy('dia')->pluck('monto', 'dia');
        $serie = [];
        foreach (CarbonPeriod::create($this->startDate, $this->endDate) as $day) {
            $k = $day->toDateString();
            $serie[] = ['date' => $k, 'total' => (float) ($porDia[$k] ?? 0)];
        }
        return $serie;
    }

    private function demandaModalidad(): array
    {
        $q = DB::table('studies')
            ->join('study_study_type', 'studies.id', '=', 'study_study_type.study_id')
            ->join('study_types', 'study_study_type.study_type_id', '=', 'study_types.id')
            ->join('modalities', 'study_types.modality_id', '=', 'modalities.id')
            ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
            ->whereBetween('studies.study_date', [$this->startDate, $this->endDate]);
        if ($this->branchId) {
            $q->where('studies.branch_id', $this->branchId);
        }
        return $q->select('modalities.name', DB::raw('COUNT(studies.id) as count'))
            ->groupBy('modalities.id', 'modalities.name')->orderByDesc('count')->limit(10)->get()
            ->map(fn ($r) => ['name' => $r->name, 'count' => (int) $r->count])->all();
    }

    private function recaudacionUnidad(): array
    {
        return Branch::orderBy('name')->get()->map(function ($b) {
            return [
                'id' => $b->id, 'name' => $b->name,
                'studies_count' => Study::where('branch_id', $b->id)->where('status', '!=', StudyStatus::CANCELADO->value)
                    ->whereBetween('study_date', [$this->startDate, $this->endDate])->count(),
                'collection' => (float) Payment::active()->where('branch_id', $b->id)
                    ->whereBetween('created_at', [$this->startDate.' 00:00:00', $this->endDate.' 23:59:59'])->sum('total'),
            ];
        })->all();
    }

    private function productividad(): array
    {
        $q = DB::table('interpretations')
            ->join('users', 'interpretations.user_id', '=', 'users.id')
            ->where('interpretations.status', 11)->where('interpretations.is_current', true)
            ->whereBetween('interpretations.approved_at', [$this->startDate.' 00:00:00', $this->endDate.' 23:59:59']);
        return $q->select('users.name', DB::raw('COUNT(interpretations.id) as count'))
            ->groupBy('users.id', 'users.name')->orderByDesc('count')->limit(10)->get()
            ->map(fn ($r) => ['name' => $r->name, 'count' => (int) $r->count])->all();
    }
}
