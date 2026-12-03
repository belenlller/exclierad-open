<?php

namespace App\Http\Controllers;

use App\Domain\Reports\ConvenioReportService;
use App\Domain\Reports\CorteService;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Payer;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use App\Support\Terms;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    /**
     * Tipos de reporte soportados por el motor.
     * El cliente envía la clave; el servidor decide qué calcular.
     */
    private const TYPES = ['directivo', 'modalidad', 'productividad', 'sabana', 'corte', 'convenio', 'pacientes_clientes', 'residentes'];

    /**
     * Renderiza la página de reportes con los datos ya calculados server-side.
     */
    public function index(Request $request): Response
    {
        [$tipo, $startDate, $endDate, $branchId] = $this->resolveFilters($request);
        $payerId = $this->payerFilter($request);

        $report = $this->buildReport($tipo, $startDate, $endDate, $branchId, $payerId, $this->convenioView($request));

        return Inertia::render('Reports', [
            'tipo' => $tipo,
            'report' => $report,
            'branches' => Branch::visibleTo(Auth::user())->orderBy('name')->get(['id', 'name']),
            // Convenios para el reporte por convenio (también los inactivos: hay periodos pasados).
            'payers' => $tipo === 'convenio' ? Payer::orderBy('name')->get(['id', 'name', 'active']) : [],
            'filters' => [
                'tipo' => $tipo,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'branch_id' => $branchId !== null ? (int) $branchId : null,
                'payer_id' => $payerId,
                'vista' => $this->convenioView($request),
            ],
            // Bloquea el selector de sucursal para roles no-admin con sucursal fija.
            'branchLocked' => $this->branchIsLocked(),
            'hiddenReports' => Terms::hiddenReports(),
        ]);
    }

    /**
     * Exporta el reporte vigente (mismos filtros) a CSV con descarga forzada.
     */
    public function export(Request $request): StreamedResponse
    {
        [$tipo, $startDate, $endDate, $branchId] = $this->resolveFilters($request);

        // El corte exporta el reporte COMPLETO del motor (detalle, bloques, cubos, pendientes).
        $rows = match ($tipo) {
            'corte' => app(CorteService::class)->csvRows(app(CorteService::class)->build($startDate, $endDate, null, $branchId)),
            'convenio' => $this->convenioExport($request, $startDate, $endDate, $branchId, 'CSV'),
            default => $this->csvRows($tipo, $this->buildReport($tipo, $startDate, $endDate, $branchId)),
        };

        $filename = "reporte_{$tipo}_{$startDate}_{$endDate}.csv";

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
        ];

        $callback = function () use ($rows) {
            $file = fopen('php://output', 'w');

            // BOM para que Excel reconozca UTF-8 (acentos correctos).
            fwrite($file, "\xEF\xBB\xBF");

            foreach ($rows as $row) {
                fputcsv($file, $row);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Reporte por convenio en PDF (membrete de la marca, hoja horizontal): lo que se le cobra a un
     * convenio en el periodo, para mandárselo con la factura. Mismos filtros que la pantalla.
     */
    public function convenioPdf(Request $request)
    {
        [, $startDate, $endDate, $branchId] = $this->resolveFilters($request);
        $report = $this->convenioReport($request, $startDate, $endDate, $branchId, 'PDF');
        $slug = Str::slug(($report['payer']['name'] ?? 'todos-los-convenios').'-'.$report['view']);

        $branch = $branchId ? Branch::find($branchId) : null;

        // Impresos v2: carta horizontal con el membrete de la sede filtrada (o de la instancia) y paginado.
        return \App\Support\Impresos\Pdf::fromView('pdf.convenio-report', [
            'report' => $report,
            'branch' => $branch?->name,
            'branchModel' => $branch,
        ], 'letter', 'landscape')->stream("convenio_{$slug}_{$startDate}_{$endDate}.pdf");
    }

    /** Reporte por convenio para exportar: con constancia en audit_log (lleva datos de pacientes). */
    private function convenioReport(Request $request, string $startDate, string $endDate, ?int $branchId, string $format): array
    {
        $payerId = $this->payerFilter($request);
        $view = $this->convenioView($request);
        $report = app(ConvenioReportService::class)->build($startDate, $endDate, $payerId, $branchId, $view);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'REPORT_EXPORT',
            'description' => sprintf('Exportó el reporte por convenio, %s (%s) de %s, %s a %s: %d estudios.',
                mb_strtolower(ConvenioReportService::viewLabel($view)), $format, $report['payer']['name'] ?? 'todos los convenios',
                $startDate, $endDate, $report['totals']['studies']),
            'new_values' => ['tipo' => 'convenio', 'vista' => $view, 'formato' => $format, 'payer_id' => $payerId, 'branch_id' => $branchId,
                'start_date' => $startDate, 'end_date' => $endDate],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return $report;
    }

    /** @return iterable<array<int, string|int|float>> */
    private function convenioExport(Request $request, string $startDate, string $endDate, ?int $branchId, string $format): iterable
    {
        return app(ConvenioReportService::class)->csvRows($this->convenioReport($request, $startDate, $endDate, $branchId, $format));
    }

    /** Vista del reporte por convenio: por cobrar (por defecto) o cobrado. */
    private function convenioView(Request $request): string
    {
        $view = (string) $request->input('vista', ConvenioReportService::VIEW_POR_COBRAR);

        return in_array($view, ConvenioReportService::VIEWS, true) ? $view : ConvenioReportService::VIEW_POR_COBRAR;
    }

    /** Convenio elegido (null = todos menos Público en General). */
    private function payerFilter(Request $request): ?int
    {
        $payerId = $request->input('payer_id');

        return is_numeric($payerId) && Payer::whereKey((int) $payerId)->exists() ? (int) $payerId : null;
    }

    /**
     * Normaliza y autoriza los filtros de entrada.
     * Para roles no-admin con sucursal asignada se fuerza su sucursal
     * (mismo criterio que WorklistController / DashboardController).
     *
     * @return array{0:string,1:string,2:string,3:?int}
     */
    private function resolveFilters(Request $request): array
    {
        $tipo = (string) $request->input('tipo', 'directivo');
        // Un tipo que no aplica al centro (terminología: en hemodiálisis, modalidad y residentes) cae al directivo.
        if (! in_array($tipo, self::TYPES, true) || in_array($tipo, Terms::hiddenReports(), true)) {
            $tipo = 'directivo';
        }

        $startDate = $request->input('start_date', Carbon::now()->startOfMonth()->toDateString());
        $endDate = $request->input('end_date', Carbon::now()->endOfMonth()->toDateString());
        // Filtro por mes (AAAA-MM), el que usa el reporte por convenio: manda sobre las fechas.
        $month = (string) $request->input('mes', '');
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $startDate = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfMonth()->toDateString();
            $endDate = Carbon::createFromFormat('Y-m-d', $month.'-01')->endOfMonth()->toDateString();
        }

        // Fuente única del alcance: quien no ve todas queda en su unidad, y sin unidad asignada no ve
        // nada (-1), en vez de ver el consolidado de todas.
        $branchId = Auth::user()->scopedBranch($request->input('branch_id'));

        return [$tipo, (string) $startDate, (string) $endDate, $branchId];
    }

    private function branchIsLocked(): bool
    {
        // Casado a su unidad si no tiene el permiso "Ver todas las unidades".
        return ! Auth::user()->seesAllBranches();
    }

    /**
     * Despacha el cálculo del reporte según el tipo.
     */
    private function buildReport(string $tipo, string $startDate, string $endDate, ?int $branchId, ?int $payerId = null,
        string $convenioView = ConvenioReportService::VIEW_POR_COBRAR): array
    {
        return match ($tipo) {
            'convenio' => app(ConvenioReportService::class)->build($startDate, $endDate, $payerId, $branchId, $convenioView),
            'modalidad' => $this->modalityReport($startDate, $endDate, $branchId),
            'productividad' => $this->productivityReport($startDate, $endDate, $branchId),
            'sabana' => $this->sabanaReport($startDate, $endDate, $branchId),
            'corte' => $this->corteReport($startDate, $endDate, $branchId),
            'pacientes_clientes' => $this->patientClientReport($startDate, $endDate, $branchId),
            'residentes' => $this->residentReport($startDate, $endDate),
            default => $this->executiveReport($startDate, $endDate, $branchId),
        };
    }

    /**
     * REPORTE DE RESIDENTES (Hospital Escuela, Fase 4). KPIs educativos por residente en el periodo:
     * volumen de prácticas, # calificadas, promedio y mediana, distribución por banda, tasa de
     * corrección (prácticas que el maestro convirtió en oficial), tiempo medio de redacción y ranking.
     */
    private function residentReport(string $startDate, string $endDate): array
    {
        $from = $startDate.' 00:00:00';
        $to = $endDate.' 23:59:59';

        $profiles = \App\Models\ResidentProfile::with('user:id,name')->where('active', true)->get();

        $rows = $profiles->map(function ($p) use ($from, $to) {
            $practices = \App\Models\Interpretation::where('user_id', $p->user_id)
                ->where('kind', 'practica')
                ->whereBetween('created_at', [$from, $to])
                ->get(['id', 'grade', 'draft_seconds']);

            $grades = $practices->whereNotNull('grade')->pluck('grade')->sort()->values();
            $median = null;
            if ($grades->count()) {
                $mid = intdiv($grades->count(), 2);
                $median = $grades->count() % 2 ? $grades[$mid] : round(($grades[$mid - 1] + $grades[$mid]) / 2, 1);
            }
            $corrections = \App\Models\Interpretation::where('kind', 'oficial')
                ->whereIn('practice_source_id', $practices->pluck('id'))->count();
            $secs = $practices->whereNotNull('draft_seconds')->pluck('draft_seconds');

            return [
                'name' => $p->user?->name,
                'grade_level' => $p->grade,
                'program' => $p->program,
                'volume' => $practices->count(),
                'graded' => $grades->count(),
                'avg' => $grades->count() ? round($grades->avg(), 1) : null,
                'median' => $median,
                'min' => $grades->min(),
                'max' => $grades->max(),
                'excelente' => $grades->where('grade', '>=', 90)->count() ?? $grades->filter(fn ($g) => $g >= 90)->count(),
                'aprobado' => $grades->filter(fn ($g) => $g >= 60 && $g < 90)->count(),
                'reprobado' => $grades->filter(fn ($g) => $g < 60)->count(),
                'correction_rate' => $practices->count() ? round($corrections / $practices->count() * 100, 1) : 0,
                'avg_minutes' => $secs->count() ? round($secs->avg() / 60, 1) : null,
            ];
        })->filter(fn ($r) => $r['volume'] > 0 || $r['graded'] > 0)
          ->sortByDesc('volume')->values();

        return [
            'title' => 'Reporte de Residentes: Hospital Escuela',
            'period' => "{$startDate} a {$endDate}",
            'rows' => $rows,
            'totals' => [
                'residentes' => $rows->count(),
                'practicas' => $rows->sum('volume'),
                'calificadas' => $rows->sum('graded'),
                'promedio_global' => $rows->where('avg', '!=', null)->avg('avg') ? round($rows->whereNotNull('avg')->avg('avg'), 1) : null,
            ],
        ];
    }

    /**
     * REPORTE PACIENTES vs CLIENTES (facturación). Universo de pacientes con estudios en el periodo
     * vs clientes fiscales a los que se les timbró. Por cliente: # facturas, # estudios y total facturado.
     */
    private function patientClientReport(string $startDate, string $endDate, ?int $branchId): array
    {
        $patientsTotal = \App\Models\Study::query()
            ->when($branchId, fn ($q, $b) => $q->where('branch_id', $b))
            ->whereBetween('study_date', [$startDate, $endDate])
            ->distinct('patient_id')->count('patient_id');

        $invoices = \App\Models\Invoice::query()
            ->where('status', 'stamped')
            ->when($branchId, fn ($q, $b) => $q->where('branch_id', $b))
            ->whereBetween('stamped_at', [$startDate.' 00:00:00', $endDate.' 23:59:59'])
            ->with('client:id,legal_name,tax_id')
            ->withCount('studies')
            ->get();

        $rows = $invoices->groupBy('client_id')->map(function ($group) {
            $client = $group->first()->client;

            return [
                'client' => $client?->legal_name ?? '—',
                'tax_id' => $client?->tax_id ?? '',
                'invoices_count' => $group->count(),
                'studies_count' => (int) $group->sum('studies_count'),
                'total_invoiced' => round((float) $group->sum('total'), 2),
            ];
        })->sortByDesc('total_invoiced')->values();

        return [
            'summary' => [
                'patients_total' => $patientsTotal,
                'clients_total' => $rows->count(),
                'invoices_total' => $invoices->count(),
                'amount_invoiced' => round((float) $invoices->sum('total'), 2),
            ],
            'rows' => $rows,
        ];
    }

    /**
     * REPORTE DIRECTIVO
     * - studyTypeCounts: conteo de estudios por tipo de estudio (servicio).
     * - payerSummary: por dependencia/convenio (payer): # pacientes y # estudios distintos,
     *   y total cobrado real derivado de `payments` (verdad del cobro, no flags).
     *
     * El conteo de estudios deriva de la tabla pivote study_study_type
     * (un estudio puede llevar varios tipos). El total cobrado se obtiene
     * uniendo payments → payment_study → studies para atribuir el cobro al payer.
     */
    private function executiveReport(string $startDate, string $endDate, ?int $branchId): array
    {
        // 1) Conteo de estudios por tipo de estudio.
        $studyTypeCounts = DB::table('study_study_type')
            ->join('studies', 'study_study_type.study_id', '=', 'studies.id')
            ->join('study_types', 'study_study_type.study_type_id', '=', 'study_types.id')
            ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
            ->where(fn ($q) => \App\Support\DayRange::between($q, 'studies.study_date', $startDate, $endDate))
            ->when($branchId, fn ($q) => $q->where('studies.branch_id', $branchId))
            ->groupBy('study_types.id', 'study_types.name')
            ->select(
                'study_types.name as study_type',
                DB::raw('COUNT(*) as studies_count')
            )
            ->orderByDesc('studies_count')
            ->get()
            ->map(fn ($r) => [
                'study_type' => $r->study_type,
                'studies_count' => (int) $r->studies_count,
            ])
            ->all();

        // 2) Pacientes y estudios distintos por dependencia/convenio (payer).
        $patientsAndStudies = DB::table('studies')
            ->join('payers', 'studies.payer_id', '=', 'payers.id')
            ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
            ->where(fn ($q) => \App\Support\DayRange::between($q, 'studies.study_date', $startDate, $endDate))
            ->when($branchId, fn ($q) => $q->where('studies.branch_id', $branchId))
            ->groupBy('payers.id', 'payers.name')
            ->select(
                'payers.id as payer_id',
                'payers.name as payer',
                DB::raw('COUNT(DISTINCT studies.patient_id) as patients_count'),
                DB::raw('COUNT(DISTINCT studies.id) as studies_count')
            )
            ->get()
            ->keyBy('payer_id');

        // 3) Total realmente cobrado por payer, derivado de payments.
        //    Se divide payments.total entre el número de estudios ligados a cada pago
        //    para no inflar el cobro cuando un pago cubre varios estudios (de payers distintos).
        $collectedByPayer = DB::table('payment_study')
            ->join('payments', 'payment_study.payment_id', '=', 'payments.id')
            ->join('studies', 'payment_study.study_id', '=', 'studies.id')
            ->joinSub(
                DB::table('payment_study')
                    ->select('payment_id', DB::raw('COUNT(*) as studies_in_payment'))
                    ->groupBy('payment_id'),
                'pc',
                'pc.payment_id',
                '=',
                'payments.id'
            )
            ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
            ->whereNull('payments.cancelled_at') // un cobro cancelado no es cobro
            ->whereDate('payments.created_at', '>=', $startDate)
            ->whereDate('payments.created_at', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('studies.branch_id', $branchId))
            ->groupBy('studies.payer_id')
            ->select(
                'studies.payer_id',
                DB::raw('SUM(payments.total / pc.studies_in_payment) as total_collected')
            )
            ->pluck('total_collected', 'payer_id');

        $payerSummary = $patientsAndStudies->map(fn ($r) => [
            'payer' => $r->payer,
            'patients_count' => (int) $r->patients_count,
            'studies_count' => (int) $r->studies_count,
            'total_collected' => round((float) ($collectedByPayer[$r->payer_id] ?? 0), 2),
        ])->values()->all();

        return [
            'studyTypeCounts' => $studyTypeCounts,
            'payerSummary' => $payerSummary,
        ];
    }

    /**
     * REPORTE POR MODALIDAD
     * Por cada modalidad: # estudios distintos y monto cobrado.
     * El monto deriva de payment_categories (amount s/IVA) × 1.16 = total c/IVA,
     * que es la verdad del cobro (no se inventan montos ni IVA).
     */
    private function modalityReport(string $startDate, string $endDate, ?int $branchId): array
    {
        // Conteo de estudios distintos por modalidad.
        $counts = DB::table('study_study_type')
            ->join('studies', 'study_study_type.study_id', '=', 'studies.id')
            ->join('study_types', 'study_study_type.study_type_id', '=', 'study_types.id')
            ->join('modalities', 'study_types.modality_id', '=', 'modalities.id')
            ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
            ->where(fn ($q) => \App\Support\DayRange::between($q, 'studies.study_date', $startDate, $endDate))
            ->when($branchId, fn ($q) => $q->where('studies.branch_id', $branchId))
            ->groupBy('modalities.id', 'modalities.name')
            ->select(
                'modalities.id as modality_id',
                'modalities.name as modality',
                DB::raw('COUNT(DISTINCT studies.id) as studies_count')
            )
            ->get()
            ->keyBy('modality_id');

        // Monto cobrado por modalidad: payment_categories.amount (s/IVA) → ×1.16 c/IVA.
        $amounts = DB::table('payment_categories')
            ->join('payments', 'payment_categories.payment_id', '=', 'payments.id')
            ->join('study_types', 'payment_categories.study_type_id', '=', 'study_types.id')
            ->join('modalities', 'study_types.modality_id', '=', 'modalities.id')
            ->whereNull('payments.cancelled_at')
            ->whereDate('payments.created_at', '>=', $startDate)
            ->whereDate('payments.created_at', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('payments.branch_id', $branchId))
            ->groupBy('modalities.id')
            ->select(
                'modalities.id as modality_id',
                DB::raw('SUM(payment_categories.amount) as amount_subtotal')
            )
            ->pluck('amount_subtotal', 'modality_id');

        $rows = $counts->map(function ($r) use ($amounts) {
            $subtotal = (float) ($amounts[$r->modality_id] ?? 0);

            return [
                'modality' => $r->modality,
                'studies_count' => (int) $r->studies_count,
                'amount' => round($subtotal * 1.16, 2), // c/IVA al 16%
            ];
        })->sortByDesc('studies_count')->values()->all();

        return ['rows' => $rows];
    }

    /**
     * REPORTE DE PRODUCTIVIDAD
     * # estudios atendidos por técnico y por radiólogo.
     * Deriva de studies.technician_id / studies.radiologist_id.
     */
    private function productivityReport(string $startDate, string $endDate, ?int $branchId): array
    {
        $byColumn = function (string $column) use ($startDate, $endDate, $branchId) {
            return DB::table('studies')
                ->join('users', "studies.{$column}", '=', 'users.id')
                ->whereNotNull("studies.{$column}")
                ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
                ->where(fn ($q) => \App\Support\DayRange::between($q, 'studies.study_date', $startDate, $endDate))
                ->when($branchId, fn ($q) => $q->where('studies.branch_id', $branchId))
                ->groupBy('users.id', 'users.name')
                ->select(
                    'users.name as name',
                    DB::raw('COUNT(studies.id) as studies_count')
                )
                ->orderByDesc('studies_count')
                ->get()
                ->map(fn ($r) => [
                    'name' => $r->name,
                    'studies_count' => (int) $r->studies_count,
                ])
                ->all();
        };

        return [
            'technicians' => $byColumn('technician_id'),
            'radiologists' => $byColumn('radiologist_id'),
        ];
    }

    /**
     * SÁBANA — reporte financiero línea por línea (modelo auditable, ver docs sabana-historial).
     *
     * - Universo: estudios NO cancelados en el rango (espejo de /main): pagados Y pendientes.
     * - Una línea por servicio asignado (pivote study_study_type, fuente de verdad de los servicios).
     * - Monto por estudio:
     *     · PAGADO  → monto real del comprobante (SUM payments.total, ya con descuento), prorrateado
     *       entre sus servicios en proporción al precio de catálogo. Cuadra con caja.
     *     · PENDIENTE → catálogo (study_costs.price s/IVA) como cuenta por cobrar.
     * - IVA = 16%; nunca se toman montos del cliente.
     */
    private function sabanaReport(string $startDate, string $endDate, ?int $branchId): array
    {
        $rows = DB::table('study_study_type')
            ->join('studies', 'study_study_type.study_id', '=', 'studies.id')
            ->join('study_types', 'study_study_type.study_type_id', '=', 'study_types.id')
            ->join('patients', 'studies.patient_id', '=', 'patients.id')
            ->join('branches', 'studies.branch_id', '=', 'branches.id')
            ->leftJoin('payers', 'studies.payer_id', '=', 'payers.id')
            ->leftJoin('study_costs', function ($j) {
                $j->on('study_costs.study_id', '=', 'study_study_type.study_id')
                  ->on('study_costs.study_type_id', '=', 'study_study_type.study_type_id');
            })
            ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
            ->where(fn ($q) => \App\Support\DayRange::between($q, 'studies.study_date', $startDate, $endDate))
            ->when($branchId, fn ($q) => $q->where('studies.branch_id', $branchId))
            ->select(
                'studies.id as study_id',
                'studies.study_date',
                'study_types.name as service',
                'branches.name as branch',
                'payers.name as payer',
                DB::raw("TRIM(CONCAT(patients.paternal_last_name, ' ', COALESCE(patients.maternal_last_name, ''), ', ', patients.first_name)) as patient"),
                DB::raw('COALESCE(study_costs.price, 0) as catalog_price') // s/IVA
            )
            ->orderByDesc('studies.study_date')
            ->orderByDesc('studies.id')
            ->get();

        if ($rows->isEmpty()) {
            return ['lines' => [], 'totals' => ['lines' => 0, 'studies' => 0, 'total' => 0, 'paid' => 0, 'pending' => 0]];
        }

        $studyIds = $rows->pluck('study_id')->unique()->values()->all();

        // Pagado real por estudio (c/IVA, con descuentos), prorrateado si un pago cubre varios estudios.
        $paidByStudy = DB::table('payment_study as ps')
            ->join('payments as p', 'ps.payment_id', '=', 'p.id')
            ->joinSub(
                DB::table('payment_study')->select('payment_id', DB::raw('COUNT(*) as n'))->groupBy('payment_id'),
                'cnt',
                'cnt.payment_id',
                '=',
                'p.id'
            )
            ->whereIn('ps.study_id', $studyIds)
            ->whereNull('p.cancelled_at') // cancelado = pendiente otra vez
            ->groupBy('ps.study_id')
            ->select('ps.study_id', DB::raw('SUM(p.total / cnt.n) as paid'))
            ->pluck('paid', 'study_id');

        // Suma de catálogo y nº de líneas por estudio (para el reparto proporcional).
        $catalogSum = [];
        $lineCount = [];
        foreach ($rows as $r) {
            $catalogSum[$r->study_id] = ($catalogSum[$r->study_id] ?? 0) + (float) $r->catalog_price;
            $lineCount[$r->study_id] = ($lineCount[$r->study_id] ?? 0) + 1;
        }

        $distributed = [];
        $seenLine = [];
        $lines = [];
        $totalCIva = 0.0;
        $totalPagado = 0.0;
        $totalPendiente = 0.0;

        foreach ($rows as $r) {
            $sid = $r->study_id;
            $catalogPrice = (float) $r->catalog_price;
            $seenLine[$sid] = ($seenLine[$sid] ?? 0) + 1;
            $isLast = $seenLine[$sid] === $lineCount[$sid];
            $isPaid = isset($paidByStudy[$sid]) && (float) $paidByStudy[$sid] > 0;

            if ($isPaid) {
                $target = round((float) $paidByStudy[$sid], 2);
                $cIva = $catalogSum[$sid] > 0
                    ? round($target * ($catalogPrice / $catalogSum[$sid]), 2)
                    : round($target / $lineCount[$sid], 2);
                $distributed[$sid] = ($distributed[$sid] ?? 0) + $cIva;
                if ($isLast) {
                    // Ajuste de redondeo en la última línea para cuadrar exacto con el comprobante.
                    $cIva = round($cIva + ($target - $distributed[$sid]), 2);
                }
                $status = 'Pagado';
                $mark = '';
                $totalPagado += $cIva;
            } else {
                $cIva = round($catalogPrice * 1.16, 2);
                $status = 'Pendiente';
                $mark = $catalogPrice <= 0 ? 'SIN PRECIO EN CATÁLOGO' : '';
                $totalPendiente += $cIva;
            }

            $sIva = round($cIva / 1.16, 2);
            $iva = round($cIva - $sIva, 2);
            $totalCIva += $cIva;

            $lines[] = [
                'study_id' => (int) $sid,
                'date' => Carbon::parse($r->study_date)->toDateString(),
                'patient' => $r->patient,
                'service' => $r->service,
                'branch' => $r->branch,
                'payer' => $r->payer ?? '—',
                'price_subtotal' => $sIva,
                'iva' => $iva,
                'price_total' => $cIva,
                'status' => $status,
                'mark' => $mark,
            ];
        }

        return [
            'lines' => $lines,
            'totals' => [
                'lines' => count($lines),
                'studies' => count($studyIds),
                'total' => round($totalCIva, 2),
                'paid' => round($totalPagado, 2),
                'pending' => round($totalPendiente, 2),
            ],
        ];
    }

    /**
     * CORTE DE CAJA del periodo: el mismo motor que el corte por cajero (App\Domain\Reports\CorteService).
     * Bloques Caja / Banco / Cobrado / No cobrado con "cuadra", cubos de facturación, por cajero,
     * por forma de pago y por fecha de cobro. Sin el detalle línea por línea (ese va en el CSV).
     */
    private function corteReport(string $startDate, string $endDate, ?int $branchId): array
    {
        $r = app(CorteService::class)->build($startDate, $endDate, null, $branchId);

        return [
            'blocks' => $r['blocks'],
            'billing' => $r['billing'],
            'byCashier' => array_map(fn ($c) => [
                'cashier' => $c['cashier'],
                'count' => $c['payments'],
                'total' => $c['pagados'],
                'caja' => $c['caja'],
                'banco' => $c['banco'],
                'no_cobrado' => $c['no_cobrado'],
            ], $r['byCashier']),
            'byMethod' => $r['byMethod'],
            'byDate' => $r['byDate'],
            'review' => $r['review'],
            'totals' => ['count' => $r['totals']['payments'], 'total' => $r['totals']['pagados']] + $r['totals'],
        ];
    }

    /**
     * Aplana el reporte a filas CSV (encabezados + datos) según el tipo.
     *
     * @return iterable<array<int,string|int|float>>
     */
    private function csvRows(string $tipo, array $report): iterable
    {
        if ($tipo === 'sabana') {
            yield ['ID Estudio', 'Fecha', 'Paciente', 'Servicio', 'Sucursal', 'Dependencia', 'Precio s/IVA', 'IVA', 'Precio c/IVA', 'Estatus', 'Marca'];
            foreach ($report['lines'] as $l) {
                yield [
                    $l['study_id'], $l['date'], $l['patient'], $l['service'], $l['branch'], $l['payer'],
                    number_format($l['price_subtotal'], 2, '.', ''),
                    number_format($l['iva'], 2, '.', ''),
                    number_format($l['price_total'], 2, '.', ''),
                    $l['status'], $l['mark'],
                ];
            }
            $t = $report['totals'];
            yield [];
            yield ['', '', '', '', '', 'TOTAL c/IVA', '', '', number_format($t['total'], 2, '.', ''), '', ''];
            yield ['', '', '', '', '', 'Pagado', '', '', number_format($t['paid'], 2, '.', ''), '', ''];
            yield ['', '', '', '', '', 'Pendiente', '', '', number_format($t['pending'], 2, '.', ''), '', ''];

            return;
        }

        if ($tipo === 'residentes') {
            yield ['Residente', 'Grado', 'Programa', 'Volumen', 'Calificadas', 'Promedio', 'Mediana',
                'Mín', 'Máx', 'Excelente(>=90)', 'Aprobado(60-89)', 'Reprobado(<60)', 'Tasa corrección %', 'Tiempo prom (min)'];
            foreach ($report['rows'] as $r) {
                yield [
                    $r['name'], $r['grade_level'], $r['program'], $r['volume'], $r['graded'],
                    $r['avg'] ?? '', $r['median'] ?? '', $r['min'] ?? '', $r['max'] ?? '',
                    $r['excelente'], $r['aprobado'], $r['reprobado'], $r['correction_rate'], $r['avg_minutes'] ?? '',
                ];
            }

            return;
        }

        if ($tipo === 'modalidad') {
            yield ['Modalidad', 'Estudios', 'Monto cobrado (c/IVA)'];
            foreach ($report['rows'] as $r) {
                yield [$r['modality'], $r['studies_count'], number_format($r['amount'], 2, '.', '')];
            }

            return;
        }

        if ($tipo === 'productividad') {
            $done = Terms::text('reportes.col_atendidos', 'Estudios atendidos');
            yield [Terms::text('reportes.col_tecnico', 'Técnico'), $done];
            foreach ($report['technicians'] as $r) {
                yield [$r['name'], $r['studies_count']];
            }
            yield [];
            yield [Terms::text('reportes.col_radiologo', 'Radiólogo'), $done];
            foreach ($report['radiologists'] as $r) {
                yield [$r['name'], $r['studies_count']];
            }

            return;
        }

        // Directivo
        $studies = Terms::text('reportes.col_estudios', 'Estudios');
        yield [Terms::text('reportes.col_tipo', 'Tipo de estudio'), $studies];
        foreach ($report['studyTypeCounts'] as $r) {
            yield [$r['study_type'], $r['studies_count']];
        }
        yield [];
        yield ['Dependencia / Convenio', 'Pacientes', $studies, 'Total cobrado'];
        foreach ($report['payerSummary'] as $r) {
            yield [
                $r['payer'],
                $r['patients_count'],
                $r['studies_count'],
                number_format($r['total_collected'], 2, '.', ''),
            ];
        }
    }
}
