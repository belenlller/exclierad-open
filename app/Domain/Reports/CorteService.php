<?php

namespace App\Domain\Reports;

use App\Domain\Billing\PaymentMethodCatalog;
use App\Domain\Billing\Services\PaymentFiscalService;
use App\Domain\Billing\TenderBreakdown;
use App\Enums\PaymentMethod;
use App\Enums\PaymentMethodKind;
use App\Enums\StudyStatus;
use App\Models\CashCut;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\PaymentChangeLog;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * CORTE DE CAJA — un solo motor para el corte por cajero, el corte maestro por unidad y el
 * reporte de corte por periodo.
 *
 * Reglas (probadas en operación real):
 *  - Se agrupa por FECHA DE COBRO (`payments.created_at`), no por fecha del estudio.
 *  - El desglose sale de las formas de pago REALES (`payment_tenders`, netas del cambio; ver
 *    TenderBreakdown), no de la forma dominante.
 *  - Bloques: CAJA (efectivo) · BANCO (tarjeta, cheque, transferencia) · COBRADO = caja + banco ·
 *    NO COBRADO (convenio, cortesía, puntos). Indicador "cuadra" si pagados = cobrado + no cobrado.
 *  - Los simulacros no cuentan en ningún total: se listan aparte. Los cobros CANCELADOS tampoco
 *    (PaymentCancellationService): se listan aparte con motivo, quién y quién autorizó, y su
 *    estudio vuelve a pendientes. Cancelar en un corte cerrado lo marca en Revisar (cambió).
 *  - Pendientes de pago: estudios del periodo sin cobro, sin cancelados ni agendados, a catálogo c/IVA.
 *  - Cubos de facturación (PaymentFiscalService): facturado / por facturar / revisar / no se factura.
 *  - "Revisar": folios dudosos, mixtos sin "qué ampara", cobros y cortes que no cuadran, y cortes
 *    cerrados cuyos totales cambiaron después del cierre.
 */
final class CorteService
{
    private const IVA = 1.16;

    /**
     * Formas que NO entran a caja: la venta cuenta, el dinero no. Es el ÚNICO punto a tocar si
     * aparece otra; coincide con PaymentMethodKind::NO_COBRADO (lo vigila una prueba).
     *
     * @var string[]
     */
    public const NOT_COLLECTED_METHODS = [
        'credito_convenio', // PaymentMethod::CREDITO (se factura al convenio)
        'cortesia',         // PaymentMethod::CORTESIA
        'puntos',           // PaymentMethod::PUNTOS (canje de la tarjeta de cliente frecuente)
    ];

    /** Totales que se fotografían al cerrar un corte y se comparan después. */
    public const SNAPSHOT_KEYS = ['payments', 'pagados', 'caja', 'banco', 'no_cobrado'];

    public function __construct(
        private readonly PaymentMethodCatalog $catalog,
        private readonly PaymentFiscalService $fiscal,
    ) {}

    /** Clase de una forma para el corte (respeta NOT_COLLECTED_METHODS). */
    public static function kindOf(string $method): string
    {
        if (in_array($method, self::NOT_COLLECTED_METHODS, true)) {
            return PaymentMethodKind::NO_COBRADO->value;
        }

        return PaymentMethod::tryFrom($method)?->kind()->value ?? PaymentMethodKind::CAJA->value;
    }

    /**
     * @param  string  $from  fecha de cobro inicial (Y-m-d)
     * @param  string  $to  fecha de cobro final (Y-m-d)
     * @param  int|null  $userId  cajero (null = todos: corte maestro)
     * @param  int|null  $branchId  unidad del cobro (null = todas)
     * @param  int|null  $pendingBranchId  unidad para los pendientes (por defecto $branchId)
     */
    public function build(string $from, string $to, ?int $userId = null, ?int $branchId = null, ?int $pendingBranchId = null): array
    {
        $labels = $this->catalog->labels();
        $payments = $this->payments($from, $to, $userId, $branchId);
        $stamped = $this->stampedPaymentIds($payments->pluck('id')->all());
        $cuts = $this->cuts($from, $to, $userId);

        $byMethod = [];
        $byCashier = [];
        $byBranch = [];
        $byDate = [];
        $cashierDays = [];
        $billing = array_fill_keys([
            PaymentFiscalService::BUCKET_FACTURADO, PaymentFiscalService::BUCKET_POR_FACTURAR,
            PaymentFiscalService::BUCKET_REVISAR, PaymentFiscalService::BUCKET_NO_SE_FACTURA,
        ], ['count' => 0, 'total' => 0.0]);
        $detail = [];
        $drills = [];
        $cancelled = [];
        $review = [];
        $pagados = 0.0;
        $count = 0;
        $discountCount = 0;
        $discountAmount = 0.0;

        foreach ($payments as $p) {
            $lines = TenderBreakdown::lines($p);
            $difference = TenderBreakdown::difference($p, $lines);
            $date = $p->created_at->toDateString();
            $cut = $cuts[$p->collected_by.'|'.$date] ?? null;
            $row = $this->detailRow($p, $lines, $labels, isset($stamped[$p->id]), $cut, $difference);

            if ($p->isCancelled()) {
                $cancelled[] = $row;

                continue;
            }
            if ($p->is_drill) {
                $drills[] = $row;

                continue;
            }

            $detail[] = $row;
            $total = round((float) $p->total, 2);
            $pagados += $total;
            $count++;

            if ((float) $p->discount_amount > 0) {
                $discountCount++;
                $discountAmount += (float) $p->discount_amount;
            }

            // Sumas de este cobro por clase; se acumulan en cajero, unidad, fecha y cajero-día.
            $sums = ['payments' => 1, 'pagados' => $total] + array_fill_keys(['caja', 'banco', 'no_cobrado'], 0.0);
            foreach ($lines as $line) {
                $method = $line['method'];
                $kind = self::kindOf($method);
                $sums[$kind] += $line['amount'];
                $byMethod[$method] ??= ['method' => $method, 'kind' => $kind, 'count' => 0, 'total' => 0.0];
                $byMethod[$method]['count']++;
                $byMethod[$method]['total'] += $line['amount'];
            }

            $cashierKey = (int) $p->collected_by;
            $cashierName = $p->collectedBy->name ?? '—';
            $branchName = $p->branch->name ?? '—';
            $dayKey = $cashierKey.'|'.$date;
            $byCashier[$cashierKey] ??= ['user_id' => $cashierKey, 'cashier' => $cashierName] + $this->emptySums();
            $byBranch[$branchName] ??= ['branch' => $branchName] + $this->emptySums();
            $byDate[$date] ??= ['date' => $date] + $this->emptySums();
            $cashierDays[$dayKey] ??= ['user_id' => $cashierKey, 'cashier' => $cashierName, 'date' => $date] + $this->emptySums();
            $this->accumulate($byCashier[$cashierKey], $sums);
            $this->accumulate($byBranch[$branchName], $sums);
            $this->accumulate($byDate[$date], $sums);
            $this->accumulate($cashierDays[$dayKey], $sums);

            // Los cubos suman lo pagado: lo facturable va al cubo del cobro; la cortesía y los
            // puntos (no son ingreso facturable) siempre van a "no se factura".
            $billing[$row['bucket']]['count']++;
            $billing[$row['bucket']]['total'] += $row['invoiceable'];
            $notInvoiceable = round($total - $row['invoiceable'], 2);
            if ($notInvoiceable > 0) {
                $billing[PaymentFiscalService::BUCKET_NO_SE_FACTURA]['total'] += $notInvoiceable;
            }

            foreach ($row['flags'] as $flag) {
                $review[] = $this->reviewItem($flag, $row);
            }
        }

        $blocks = $this->blocks($byMethod, $labels);
        $caja = $blocks['caja']['total'];
        $banco = $blocks['banco']['total'];
        $noCobrado = $blocks['no_cobrado']['total'];
        $cobrado = round($caja + $banco, 2);
        $pagados = round($pagados, 2);
        $diferencia = round($pagados - ($cobrado + $noCobrado), 2);

        foreach ($cashierDays as $day) {
            $review = array_merge($review, $this->cutReview($day, $cuts[$day['user_id'].'|'.$day['date']] ?? null));
        }

        $pending = $this->pending($from, $to, $pendingBranchId ?? $branchId);
        $pendingTotal = round(array_sum(array_column($pending, 'total')), 2);

        return [
            'period' => ['from' => $from, 'to' => $to],
            'blocks' => $blocks,
            'totals' => [
                'payments' => $count,
                'pagados' => $pagados,
                'caja' => $caja,
                'banco' => $banco,
                'cobrado' => $cobrado,
                'no_cobrado' => $noCobrado,
                // Invariante del corte: pagados = cobrado + no cobrado.
                'cuadra' => abs($diferencia) < 0.01,
                'diferencia' => $diferencia,
                'pendientes' => $pendingTotal,
                'venta' => round($pagados + $pendingTotal, 2),
                'discount_count' => $discountCount,
                'discount_amount' => round($discountAmount, 2),
                'drills_count' => count($drills),
                'drills_total' => round(array_sum(array_column($drills, 'total')), 2),
                'cancelled_count' => count($cancelled),
                'cancelled_total' => round(array_sum(array_column($cancelled, 'total')), 2),
            ],
            'billing' => array_map(fn ($b) => ['count' => $b['count'], 'total' => round($b['total'], 2)], $billing),
            'byMethod' => $this->byMethodRows($byMethod, $labels),
            'byCashier' => $this->roundRows(array_values($byCashier)),
            'byBranch' => $this->roundRows(array_values($byBranch)),
            'byDate' => $this->roundRows(array_values($byDate)),
            'cuts' => $this->cutRows($cashierDays, $cuts),
            'detail' => $detail,
            'drills' => $drills,
            'cancelled' => $cancelled,
            'pending' => $pending,
            'review' => $review,
            'changes' => $this->changes($payments->pluck('id')->all(), $from, $to, $userId),
        ];
    }

    /** Subconjunto de totales que se fotografía al cerrar un corte. */
    public static function snapshot(array $report): array
    {
        return array_intersect_key($report['totals'], array_flip(self::SNAPSHOT_KEYS));
    }

    /**
     * Filas CSV del corte (Excel abre el CSV con BOM UTF-8 que agrega quien lo escribe).
     *
     * @return iterable<array<int, string|int|float>>
     */
    public function csvRows(array $report): iterable
    {
        $n = fn ($v) => number_format((float) $v, 2, '.', '');
        $t = $report['totals'];

        yield ['Corte de caja', $report['period']['from'].' a '.$report['period']['to']];
        yield [];
        yield ['Bloque', 'Forma de pago', 'Cobros', 'Monto'];
        foreach (['caja', 'banco', 'no_cobrado'] as $key) {
            foreach ($report['blocks'][$key]['rows'] as $r) {
                yield [$report['blocks'][$key]['label'], $r['label'], $r['count'], $n($r['total'])];
            }
            yield [$report['blocks'][$key]['label'], 'Total', '', $n($report['blocks'][$key]['total'])];
        }
        yield ['Cobrado (caja + banco)', '', '', $n($t['cobrado'])];
        yield ['Pagados', '', $t['payments'], $n($t['pagados'])];
        yield ['Cuadra', $t['cuadra'] ? 'Sí' : 'No', '', $n($t['diferencia'])];
        yield [];
        yield ['Facturación', 'Cobros', 'Monto'];
        foreach ($report['billing'] as $bucket => $b) {
            yield [self::bucketLabel($bucket), $b['count'], $n($b['total'])];
        }
        yield [];
        yield ['Fecha', 'Hora', 'Nota', 'Cajero', 'Unidad', 'Paciente', 'Servicios', 'Dependencia',
            'Formas de pago', 'Intención', 'Folio factura', 'Cubo', 'Descuento', 'Total', 'Observaciones'];
        foreach ($report['detail'] as $d) {
            yield [
                $d['date'], $d['time'], $d['receipt_folio'], $d['cashier'], $d['branch'], $d['patient'],
                $d['services'], $d['payer'],
                implode(' + ', array_map(fn ($tn) => $tn['label'].' '.$n($tn['amount']), $d['tenders'])),
                $d['intent_label'], $d['billing_folio'] ?? '', self::bucketLabel($d['bucket']),
                $n($d['discount']), $n($d['total']), implode('; ', array_map([self::class, 'flagLabel'], $d['flags'])),
            ];
        }
        if ($report['cancelled'] ?? []) {
            yield [];
            yield ['Cancelados (no cuentan)', 'Hora', 'Nota', 'Cajero', 'Paciente', 'Servicios', 'Total',
                'Cancelado', 'Por', 'Autorizó', 'Motivo'];
            foreach ($report['cancelled'] as $d) {
                yield [$d['date'], $d['time'], $d['receipt_folio'], $d['cashier'], $d['patient'], $d['services'],
                    $n($d['total']), $d['cancelled_at'], $d['cancelled_by'], $d['cancel_authorized_by'], $d['cancel_reason']];
            }
        }
        if ($report['drills']) {
            yield [];
            yield ['Simulacros (no cuentan)'];
            foreach ($report['drills'] as $d) {
                yield [$d['date'], $d['time'], $d['receipt_folio'], $d['cashier'], $d['branch'], $d['patient'],
                    $d['services'], $d['payer'], '', '', '', '', '', $n($d['total']), 'Simulacro'];
            }
        }
        yield [];
        yield ['Pendientes de pago', 'Paciente', 'Unidad', 'Dependencia', 'Monto c/IVA'];
        foreach ($report['pending'] as $p) {
            yield [$p['date'], $p['patient'], $p['branch'], $p['payer'], $n($p['total'])];
        }
    }

    /**
     * Columnas de la hoja impresa del corte para un renglón del detalle (montos netos del cambio):
     * efectivo, tarjeta (débito/crédito), cheque o transferencia, y no cobrado. Más lo entregado
     * en efectivo (bruto) para el renglón «entregado / cambio».
     *
     * @return array{efectivo: float, tarjeta: float, otros_banco: float, no_cobrado: float, entregado: float}
     */
    public static function sheetColumns(array $row): array
    {
        $cols = ['efectivo' => 0.0, 'tarjeta' => 0.0, 'otros_banco' => 0.0, 'no_cobrado' => 0.0, 'entregado' => 0.0];
        foreach ($row['tenders'] as $t) {
            $col = match (true) {
                $t['kind'] === PaymentMethodKind::NO_COBRADO->value => 'no_cobrado',
                $t['method'] === PaymentMethod::EFECTIVO->value => 'efectivo',
                in_array($t['method'], [PaymentMethod::TARJETA_DEBITO->value, PaymentMethod::TARJETA_CREDITO->value], true) => 'tarjeta',
                default => 'otros_banco',
            };
            $cols[$col] += $t['amount'];
            if ($t['method'] === PaymentMethod::EFECTIVO->value) {
                $cols['entregado'] += $t['gross'];
            }
        }

        return array_map(fn ($v) => round($v, 2), $cols);
    }

    public static function bucketLabel(string $bucket): string
    {
        return match ($bucket) {
            PaymentFiscalService::BUCKET_FACTURADO => 'Facturado',
            PaymentFiscalService::BUCKET_POR_FACTURAR => 'Por facturar',
            PaymentFiscalService::BUCKET_REVISAR => 'Revisar',
            default => 'No se factura',
        };
    }

    public static function flagLabel(string $flag): string
    {
        return match ($flag) {
            'folio_dudoso' => 'Folio de factura dudoso',
            'mixto_sin_ampara' => 'Mixto sin "qué ampara"',
            'no_cuadra' => 'Las formas de pago no suman el total',
            default => $flag,
        };
    }

    // ─────────────────────────────── piezas ───────────────────────────────

    private function payments(string $from, string $to, ?int $userId, ?int $branchId): Collection
    {
        return Payment::query()
            ->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->when($userId, fn ($q) => $q->where('collected_by', $userId))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->with([
                'tenders.covers.studyType:id,name',
                'collectedBy:id,name',
                'branch:id,name',
                'discountReason:id,name',
                'discountApprovedBy:id,name',
                'cancelledBy:id,name',
                'cancelAuthorizedBy:id,name',
                'studies' => fn ($q) => $q->with([
                    'patient:id,first_name,paternal_last_name,maternal_last_name',
                    'payer:id,name',
                    'costs:id,study_id,study_type_id',
                    'costs.studyType:id,name',
                ]),
            ])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /** @return array<string, CashCut> "userId|Y-m-d" => corte cerrado */
    private function cuts(string $from, string $to, ?int $userId): array
    {
        return CashCut::current()
            ->with('closedBy:id,name')
            // whereDate: en SQLite la columna date se guarda con hora (00:00:00).
            ->whereDate('cut_date', '>=', $from)
            ->whereDate('cut_date', '<=', $to)
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->get()
            ->keyBy(fn (CashCut $c) => $c->user_id.'|'.$c->cut_date->toDateString())
            ->all();
    }

    private function detailRow(Payment $p, array $lines, array $labels, bool $stamped, ?CashCut $cut, float $difference): array
    {
        $study = $p->studies->first();
        $serviceLines = $p->studies->flatMap(fn ($s) => $s->costs->map(fn ($c) => [
            'key' => $s->id.':'.$c->study_type_id,
            'label' => ($c->studyType->name ?? 'Servicio').($p->studies->count() > 1 ? " (#{$s->id})" : ''),
        ]))->values()->all();
        $serviceLabels = array_column($serviceLines, 'label', 'key');

        $tenders = [];
        $missingCovers = false;
        foreach ($lines as $line) {
            $tender = $line['tender_id'] ? $p->tenders->firstWhere('id', $line['tender_id']) : null;
            $coverKeys = $tender ? $tender->covers->map(fn ($c) => $c->study_id.':'.$c->study_type_id)->all() : [];
            if (count($lines) > 1 && $coverKeys === []) {
                $missingCovers = true;
            }
            $tenders[] = [
                'id' => $line['tender_id'],
                'method' => $line['method'],
                'label' => $labels[$line['method']] ?? $line['method'],
                'kind' => self::kindOf($line['method']),
                'amount' => $line['amount'],
                'gross' => $tender ? round((float) $tender->amount, 2) : $line['amount'],
                'card_last4' => $tender?->card_last4,
                'card_bank' => $tender?->card_bank,
                'reference' => $tender?->reference,
                'covers' => $coverKeys,
                'covers_labels' => count($lines) === 1 && $coverKeys === []
                    ? ['Todos los servicios']
                    : array_values(array_map(fn ($k) => $serviceLabels[$k] ?? $k, $coverKeys)),
            ];
        }

        $bucket = $this->fiscal->bucket($p, $stamped, $lines);
        $flags = [];
        if ($bucket === PaymentFiscalService::BUCKET_REVISAR) {
            $flags[] = 'folio_dudoso';
        }
        if ($missingCovers) {
            $flags[] = 'mixto_sin_ampara';
        }
        if (abs($difference) >= 0.01) {
            $flags[] = 'no_cuadra';
        }

        $effective = $this->fiscal->effectiveIntent($p, $lines);

        return [
            'payment_id' => (int) $p->id,
            'receipt_folio' => $p->receipt_folio ? (string) $p->receipt_folio : '—',
            'date' => $p->created_at->toDateString(),
            'time' => $p->created_at->format('H:i'),
            'cashier_id' => (int) $p->collected_by,
            'cashier' => $p->collectedBy->name ?? '—',
            'branch' => $p->branch->name ?? '—',
            'patient' => $this->patientName($study?->patient),
            'services' => implode(', ', array_column($serviceLines, 'label')),
            'service_lines' => $serviceLines,
            'payer' => $study?->payer?->name ?? '—',
            'tenders' => $tenders,
            'invoice_intent' => $p->invoice_intent,
            'effective_intent' => $effective,
            'intent_label' => PaymentFiscalService::intentLabel($effective)
                .($p->invoice_intent === null && $effective !== null ? ' (sin marca)' : ''),
            'billing_folio' => $p->billing_folio,
            'stamped' => $stamped,
            'bucket' => $bucket,
            'invoiceable' => $this->fiscal->invoiceableAmount($p, $lines),
            'sat_form' => $this->fiscal->satFormaPago($p, $lines),
            'discount' => round((float) $p->discount_amount, 2),
            'discount_reason' => $p->discountReason?->name,
            'discount_approved_by' => $p->discountApprovedBy?->name,
            'total' => round((float) $p->total, 2),
            'change' => round((float) ($p->change_given ?? 0), 2),
            'notes' => $p->notes,
            'is_drill' => (bool) $p->is_drill,
            'cancelled' => $p->isCancelled(),
            'cancelled_at' => $p->cancelled_at?->format('Y-m-d H:i'),
            'cancelled_by' => $p->cancelledBy?->name,
            'cancel_authorized_by' => $p->cancelAuthorizedBy?->name,
            'cancel_reason' => $p->cancel_reason,
            'cut_closed' => $cut !== null,
            'difference' => $difference,
            'flags' => $flags,
        ];
    }

    private function reviewItem(string $flag, array $row): array
    {
        $message = match ($flag) {
            'folio_dudoso' => "El folio de factura «{$row['billing_folio']}» no parece un folio.",
            'mixto_sin_ampara' => 'Pago mixto sin "qué ampara" en alguna forma de pago.',
            'no_cuadra' => 'Las formas de pago no suman el total del cobro (diferencia $'.number_format($row['difference'], 2).').',
            default => $flag,
        };

        return [
            'kind' => $flag,
            'label' => self::flagLabel($flag),
            'payment_id' => $row['payment_id'],
            'receipt_folio' => $row['receipt_folio'],
            'cashier' => $row['cashier'],
            'date' => $row['date'],
            'message' => $message,
        ];
    }

    /** Revisión del corte de un cajero en un día: que cuadre y que no haya cambiado tras cerrarse. */
    private function cutReview(array $day, ?CashCut $cut): array
    {
        $items = [];
        $diff = round($day['pagados'] - ($day['caja'] + $day['banco'] + $day['no_cobrado']), 2);
        if (abs($diff) >= 0.01) {
            $items[] = [
                'kind' => 'corte_no_cuadra',
                'label' => 'Corte que no cuadra',
                'payment_id' => null,
                'receipt_folio' => null,
                'cashier' => $day['cashier'],
                'date' => $day['date'],
                'message' => 'Pagados no es igual a cobrado + no cobrado (diferencia $'.number_format($diff, 2).').',
            ];
        }

        if ($cut && is_array($cut->totals)) {
            $now = ['payments' => $day['payments']] + array_map(fn ($v) => round($v, 2), array_intersect_key($day, array_flip(['pagados', 'caja', 'banco', 'no_cobrado'])));
            $changed = [];
            foreach (self::SNAPSHOT_KEYS as $k) {
                if (abs((float) ($cut->totals[$k] ?? 0) - (float) ($now[$k] ?? 0)) >= 0.01) {
                    $changed[] = $k;
                }
            }
            if ($changed) {
                $items[] = [
                    'kind' => 'corte_cambio',
                    'label' => 'Corte cerrado que cambió',
                    'payment_id' => null,
                    'receipt_folio' => null,
                    'cashier' => $day['cashier'],
                    'date' => $day['date'],
                    'message' => 'Los totales cambiaron después del cierre ('.implode(', ', $changed).'). Revisa la bitácora.',
                ];
            }
        }

        return $items;
    }

    /** Bloques Caja / Banco / No cobrado, con TODAS sus formas (también en cero) para un formato fijo. */
    private function blocks(array $byMethod, array $labels): array
    {
        $blocks = [];
        foreach (PaymentMethodKind::cases() as $kind) {
            $rows = [];
            $methods = array_values(array_unique(array_merge(
                $kind === PaymentMethodKind::NO_COBRADO ? self::NOT_COLLECTED_METHODS : array_diff(PaymentMethod::valuesOfKind($kind), self::NOT_COLLECTED_METHODS),
                array_keys(array_filter($byMethod, fn ($m) => $m['kind'] === $kind->value)),
            )));
            foreach ($methods as $method) {
                $rows[] = [
                    'method' => $method,
                    'label' => $method === PaymentMethod::PUNTOS->value
                        ? 'Puntos canjeados (no cobrado)'
                        : ($labels[$method] ?? $method),
                    'count' => $byMethod[$method]['count'] ?? 0,
                    'total' => round($byMethod[$method]['total'] ?? 0, 2),
                ];
            }
            $blocks[$kind->value] = [
                'label' => $kind->label(),
                'rows' => $rows,
                'total' => round(array_sum(array_column($rows, 'total')), 2),
            ];
        }

        return $blocks;
    }

    private function byMethodRows(array $byMethod, array $labels): array
    {
        $rows = array_map(fn ($m) => [
            'method' => $labels[$m['method']] ?? $m['method'],
            'key' => $m['method'],
            'kind' => $m['kind'],
            'collected' => $m['kind'] !== PaymentMethodKind::NO_COBRADO->value,
            'count' => $m['count'],
            'total' => round($m['total'], 2),
        ], array_values($byMethod));
        usort($rows, fn ($a, $b) => $b['total'] <=> $a['total']);

        return $rows;
    }

    private function cutRows(array $cashierDays, array $cuts): array
    {
        $rows = [];
        foreach ($cashierDays as $key => $day) {
            $cut = $cuts[$key] ?? null;
            $rows[] = [
                'user_id' => $day['user_id'],
                'cashier' => $day['cashier'],
                'date' => $day['date'],
                'pagados' => round($day['pagados'], 2),
                'closed' => $cut !== null,
                'closed_at' => $cut?->closed_at?->format('Y-m-d H:i'),
                'close_type' => $cut?->close_type,
                'closed_by' => $cut ? ($cut->closedBy->name ?? 'Sistema (automático)') : null,
            ];
        }

        return $rows;
    }

    /** Pendientes de pago: estudios del periodo sin cobro vigente, sin cancelados ni agendados. */
    private function pending(string $from, string $to, ?int $branchId): array
    {
        $rows = DB::table('studies')
            ->leftJoin('patients as pa', 'pa.id', '=', 'studies.patient_id')
            ->leftJoin('branches as br', 'br.id', '=', 'studies.branch_id')
            ->leftJoin('payers as py', 'py.id', '=', 'studies.payer_id')
            ->leftJoin('doctors as dr', 'dr.id', '=', 'studies.doctor_id')
            ->whereNotIn('studies.status', [StudyStatus::CANCELADO->value, StudyStatus::AGENDADO->value])
            ->whereBetween('studies.study_date', [$from.' 00:00:00', $to.' 23:59:59'])
            ->when($branchId, fn ($q) => $q->where('studies.branch_id', $branchId))
            // Sin cobro VIGENTE: un estudio cuyo cobro se canceló vuelve a estar pendiente.
            ->whereNotExists(fn ($q) => $q->from('payment_study as ps_p')
                ->join('payments as p_p', 'p_p.id', '=', 'ps_p.payment_id')
                ->whereNull('p_p.cancelled_at')
                ->whereColumn('ps_p.study_id', 'studies.id'))
            ->select(
                'studies.id as study_id',
                'studies.study_date',
                'pa.first_name',
                'pa.paternal_last_name',
                'pa.maternal_last_name',
                'br.name as branch',
                'py.name as payer',
                'dr.name as doctor',
                DB::raw('(SELECT COALESCE(SUM(sc_p.price), 0) FROM study_costs sc_p WHERE sc_p.study_id = studies.id) as catalog'),
            )
            ->orderBy('studies.study_date')
            ->get();

        // Nombres de servicios en PHP: GROUP_CONCAT no se escribe igual en MySQL y en SQLite.
        $services = DB::table('study_study_type')
            ->join('study_types', 'study_types.id', '=', 'study_study_type.study_type_id')
            ->whereIn('study_study_type.study_id', $rows->pluck('study_id')->all() ?: [0])
            ->get(['study_study_type.study_id', 'study_types.name'])
            ->groupBy('study_id')
            ->map(fn ($g) => $g->pluck('name')->implode(', '));

        return $rows
            ->map(fn ($r) => [
                'study_id' => (int) $r->study_id,
                'date' => Carbon::parse($r->study_date)->toDateString(),
                'patient' => $this->patientNameFromRow($r),
                'services' => (string) ($services[$r->study_id] ?? ''),
                'branch' => $r->branch ?? '—',
                'payer' => $r->payer ?? '—',
                'doctor' => $r->doctor ?? '—',
                'total' => round((float) $r->catalog * self::IVA, 2),
            ])
            ->all();
    }

    /** @return array<int, true> */
    private function stampedPaymentIds(array $paymentIds): array
    {
        if (! $paymentIds) {
            return [];
        }

        return DB::table('invoice_payment')
            ->join('invoices', 'invoices.id', '=', 'invoice_payment.invoice_id')
            ->whereIn('invoice_payment.payment_id', $paymentIds)
            ->where('invoices.status', 'stamped')
            ->pluck('invoice_payment.payment_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }

    /** Bitácora de cambios de los cobros del corte (más reciente primero). */
    private function changes(array $paymentIds, string $from, string $to, ?int $userId): array
    {
        // Reaperturas de los cortes del periodo (renglones del corte, sin cobro), vigentes o no.
        $cutIds = CashCut::query()
            ->whereDate('cut_date', '>=', $from)
            ->whereDate('cut_date', '<=', $to)
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->pluck('id')->all();
        if (! $paymentIds && ! $cutIds) {
            return [];
        }

        return PaymentChangeLog::query()
            ->with('user:id,name')
            ->where(fn ($q) => $q->whereIn('payment_id', $paymentIds ?: [0])
                ->orWhere(fn ($w) => $w->whereNull('payment_id')->whereIn('cash_cut_id', $cutIds ?: [0])))
            ->orderByDesc('id')
            ->limit(300)
            ->get()
            ->map(fn (PaymentChangeLog $c) => [
                'id' => $c->id,
                'payment_id' => $c->payment_id,
                'field' => $c->field,
                'old' => $c->old_value,
                'new' => $c->new_value,
                'reason' => $c->reason,
                'after_close' => $c->after_close,
                'user' => $c->user->name ?? '—',
                'at' => $c->created_at?->format('Y-m-d H:i'),
            ])
            ->all();
    }

    private function accumulate(array &$agg, array $sums): void
    {
        foreach ($sums as $k => $v) {
            $agg[$k] += $v;
        }
    }

    private function emptySums(): array
    {
        return ['payments' => 0, 'pagados' => 0.0, 'caja' => 0.0, 'banco' => 0.0, 'no_cobrado' => 0.0];
    }

    private function roundRows(array $rows): array
    {
        return array_map(function ($r) {
            foreach (['pagados', 'caja', 'banco', 'no_cobrado'] as $k) {
                $r[$k] = round($r[$k], 2);
            }
            $r['cobrado'] = round($r['caja'] + $r['banco'], 2);

            return $r;
        }, $rows);
    }

    private function patientName(?Patient $patient): string
    {
        if (! $patient) {
            return '—';
        }

        return trim(implode(' ', array_filter([
            $patient->paternal_last_name,
            $patient->maternal_last_name,
            $patient->first_name,
        ]))) ?: '—';
    }

    private function patientNameFromRow(object $row): string
    {
        return trim(implode(' ', array_filter([
            $row->paternal_last_name ?? null,
            $row->maternal_last_name ?? null,
            $row->first_name ?? null,
        ]))) ?: '—';
    }
}
