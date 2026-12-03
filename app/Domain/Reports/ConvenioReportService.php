<?php

namespace App\Domain\Reports;

use App\Domain\Billing\TenderBreakdown;
use App\Enums\PaymentMethod;
use App\Enums\PaymentMethodKind;
use App\Enums\StudyStatus;
use App\Models\Invoice;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\Study;
use Illuminate\Support\Collection;

/**
 * REPORTE POR CONVENIO (P1 de caja), o «Reporte de dependencia»: por convenio o pagador (instituciones, aseguradoras,
 * empresas…) y periodo, qué se le debe cobrar, es decir, lo que NO se cobró en caja.
 *
 * Dos vistas:
 *  - «Por cobrar al convenio» (la principal): estudios del convenio que no se cobraron en caja, con
 *    su precio de convenio, y la parte de convenio de los cobrados como «crédito convenio» (en un
 *    coaseguro, lo que el paciente pagó en caja no cuenta). No entran lo ya pagado en caja, lo ya
 *    cobrado con factura concentradora, ni lo cancelado (estudios cancelados o cobros cancelados).
 *  - «Cobrado»: lo que sí se cobró de esos estudios, en caja (paciente) o al convenio (concentradora).
 *
 * Por qué no basta la factura concentradora: su lista solo trae estudios SIN cobro (un estudio
 * cobrado en caja como «crédito convenio» ya no aparece), sin orden médica, con tope de 500 y sin
 * exportar. Se reutilizan sus verdades: el precio del convenio es `study_costs.price` (s/IVA, el de
 * la lista del convenio al registrar) × 1.16, y lo facturado sale de `invoice_study`/`invoice_payment`.
 *
 * Reglas:
 *  - Universo: estudios del convenio con fecha de estudio en el periodo, sin cancelados ni agendados.
 *    Sin convenio elegido: todos menos «Público en General».
 *  - Una línea por servicio con su precio de convenio (s/IVA, IVA 16 % y c/IVA), folio y fecha de la
 *    orden médica (columna reservada: el sistema todavía no los captura), estado del estudio y cobro.
 *  - Reparto de los cobros VIGENTES (los cancelados no cuentan):
 *      · sin cobro → todo el precio c/IVA queda por cobrar al convenio;
 *      · cobro de factura concentradora → todo el cobro ya se le cobró al convenio;
 *      · cobro en caja → lo pagado con «crédito convenio» queda por cobrar al convenio; efectivo,
 *        tarjeta, cheque y transferencia los pagó el paciente; cortesía y puntos, nadie.
 *    Un cobro de varios estudios se reparte por su precio de catálogo; dentro del estudio, por
 *    servicio, con el ajuste de centavos en la última línea (como la Sábana).
 */
final class ConvenioReportService
{
    private const IVA = 1.16;

    public const VIEW_POR_COBRAR = 'por_cobrar';

    public const VIEW_COBRADO = 'cobrado';

    public const VIEWS = [self::VIEW_POR_COBRAR, self::VIEW_COBRADO];

    public const COBRO_LABELS = [
        'pendiente' => 'Sin cobro',
        'credito' => 'Crédito convenio',
        'concentradora' => 'Concentradora',
        'pagado' => 'Pagado en caja',
    ];

    /** Sumas por convenio y totales (todas c/IVA salvo subtotal e IVA del precio de convenio). */
    private const SUMS = ['subtotal', 'iva', 'total', 'due', 'due_subtotal', 'due_iva', 'pending', 'credit',
        'patient_paid', 'convenio_paid', 'collected', 'invoiced'];

    /**
     * @param  string  $from  fecha de estudio inicial (Y-m-d)
     * @param  string  $to  fecha de estudio final (Y-m-d)
     * @param  int|null  $payerId  convenio (null = todos menos Público en General)
     * @param  int|null  $branchId  unidad del estudio (null = todas)
     * @param  string  $view  por_cobrar (lo que se le factura al convenio) o cobrado
     */
    public function build(string $from, string $to, ?int $payerId = null, ?int $branchId = null, string $view = self::VIEW_POR_COBRAR): array
    {
        $view = in_array($view, self::VIEWS, true) ? $view : self::VIEW_POR_COBRAR;

        $lines = [];
        foreach ($this->studies($from, $to, $payerId, $branchId) as $study) {
            foreach ($this->studyLines($study) as $line) {
                if ($view === self::VIEW_COBRADO ? $line['collected'] > 0 : $line['due'] > 0) {
                    $lines[] = $line;
                }
            }
        }

        $byPayer = [];
        $studyIds = [];
        foreach ($lines as $line) {
            $name = $line['payer'];
            $byPayer[$name] ??= ['payer' => $name, 'studies' => 0, 'lines' => 0] + array_fill_keys(self::SUMS, 0.0);
            if (! isset($studyIds[$name][$line['study_id']])) {
                $studyIds[$name][$line['study_id']] = true;
                $byPayer[$name]['studies']++;
            }
            $byPayer[$name]['lines']++;
            $amounts = $line + [
                'due_subtotal' => round($line['due'] / self::IVA, 2),
                'pending' => $line['cobro'] === 'pendiente' ? $line['due'] : 0.0,
                'credit' => $line['cobro'] === 'credito' ? $line['due'] : 0.0,
                'invoiced' => $line['invoice'] ? ($view === self::VIEW_COBRADO ? $line['collected'] : $line['due']) : 0.0,
            ];
            $amounts['due_iva'] = round($line['due'] - $amounts['due_subtotal'], 2);
            foreach (self::SUMS as $k) {
                $byPayer[$name][$k] += $amounts[$k];
            }
        }

        $byPayer = array_values(array_map(fn ($p) => array_map(fn ($v) => is_float($v) ? round($v, 2) : $v, $p), $byPayer));
        usort($byPayer, fn ($a, $b) => strcmp($a['payer'], $b['payer']));
        $totals = ['studies' => array_sum(array_column($byPayer, 'studies')), 'lines' => count($lines)];
        foreach (self::SUMS as $k) {
            $totals[$k] = round(array_sum(array_column($byPayer, $k)), 2);
        }

        return [
            'view' => $view,
            'period' => ['from' => $from, 'to' => $to],
            'payer' => $payerId ? Payer::find($payerId, ['id', 'name'])?->only(['id', 'name']) : null,
            'lines' => $lines,
            'byPayer' => $byPayer,
            'totals' => $totals,
        ];
    }

    public static function viewLabel(string $view): string
    {
        return $view === self::VIEW_COBRADO ? 'Cobrado' : 'Por cobrar al convenio';
    }

    /**
     * Filas CSV (Excel abre el CSV con BOM UTF-8 que agrega quien lo escribe).
     *
     * @return iterable<array<int, string|int|float>>
     */
    public function csvRows(array $report): iterable
    {
        $n = fn ($v) => number_format((float) $v, 2, '.', '');
        $t = $report['totals'];
        $cobrado = $report['view'] === self::VIEW_COBRADO;

        yield ['Reporte por convenio · '.self::viewLabel($report['view']), $report['payer']['name'] ?? 'Todos los convenios',
            $report['period']['from'].' a '.$report['period']['to']];
        yield [];
        yield ['Convenio', 'Fecha', 'Estudio', 'Paciente', 'Servicio', 'Folio orden', 'Fecha orden', 'Estado',
            'Precio s/IVA', 'IVA', 'Precio c/IVA', ...($cobrado
                ? ['Cobrado al paciente', 'Cobrado al convenio', 'Total cobrado']
                : ['Por cobrar al convenio']), 'Cobro', 'Nota', 'Factura'];
        foreach ($report['lines'] as $l) {
            yield [$l['payer'], $l['date'], $l['study_id'], $l['patient'], $l['service'], $l['order_folio'] ?? '',
                $l['order_date'] ?? '', $l['status'], $n($l['subtotal']), $n($l['iva']), $n($l['total']), ...($cobrado
                    ? [$n($l['patient_paid']), $n($l['convenio_paid']), $n($l['collected'])]
                    : [$n($l['due'])]), $l['cobro_label'], $l['receipt_folio'] ?? '', $l['invoice'] ?? ''];
        }
        yield [];
        $head = $cobrado
            ? ['Cobrado al paciente', 'Cobrado al convenio', 'Total cobrado', 'Facturado']
            : ['Por cobrar s/IVA', 'IVA', 'Por cobrar c/IVA', 'Sin cobro', 'Crédito convenio', 'Facturado'];
        $values = fn (array $r) => $cobrado
            ? [$n($r['patient_paid']), $n($r['convenio_paid']), $n($r['collected']), $n($r['invoiced'])]
            : [$n($r['due_subtotal']), $n($r['due_iva']), $n($r['due']), $n($r['pending']), $n($r['credit']), $n($r['invoiced'])];
        yield ['Resumen por convenio', 'Estudios', 'Servicios', ...$head];
        foreach ($report['byPayer'] as $p) {
            yield [$p['payer'], $p['studies'], $p['lines'], ...$values($p)];
        }
        yield ['TOTAL', $t['studies'], $t['lines'], ...$values($t)];
    }

    // ─────────────────────────────── piezas ───────────────────────────────

    /** @return Collection<int, Study> */
    private function studies(string $from, string $to, ?int $payerId, ?int $branchId): Collection
    {
        $publicIds = $payerId ? [] : Payer::where('name', 'like', '%Público en General%')->pluck('id')->all();

        return Study::query()
            ->whereNotIn('status', [StudyStatus::CANCELADO->value, StudyStatus::AGENDADO->value])
            ->whereBetween('study_date', [$from.' 00:00:00', $to.' 23:59:59'])
            ->when($payerId, fn ($q) => $q->where('payer_id', $payerId))
            ->when(! $payerId, fn ($q) => $q->whereNotNull('payer_id')->whereNotIn('payer_id', $publicIds ?: [0]))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->with([
                'patient:id,first_name,paternal_last_name,maternal_last_name',
                'payer:id,name',
                'studyTypes:id,name',
                'costs:id,study_id,study_type_id,price',
                'invoices:id,type,status,series,folio,uuid',
                // Solo cobros vigentes (Study::payments); con sus formas, sus estudios (para repartir) y facturas.
                'payments' => fn ($q) => $q->with([
                    'tenders:id,payment_id,method,amount',
                    'studies:id',
                    'studies.costs:id,study_id,price',
                    'invoices:id,type,status,series,folio,uuid',
                ]),
            ])
            ->orderBy('study_date')
            ->orderBy('id')
            ->get();
    }

    /** Líneas (una por servicio) de un estudio con el reparto: por cobrar al convenio / cobrado. */
    private function studyLines(Study $study): array
    {
        $costs = $study->costs->keyBy('study_type_id');
        $services = $study->studyTypes->map(fn ($t) => [
            'name' => $t->name,
            'price' => round((float) ($costs[$t->id]->price ?? 0), 2),
        ])->values()->all();
        // Un costo sin servicio en el pivote (datos viejos) también se cobra: se lista.
        foreach ($costs as $typeId => $cost) {
            if (! $study->studyTypes->contains('id', $typeId)) {
                $services[] = ['name' => 'Servicio #'.$typeId, 'price' => round((float) $cost->price, 2)];
            }
        }
        if ($services === []) {
            $services[] = ['name' => 'Sin servicio', 'price' => 0.0];
        }

        $catalog = array_sum(array_column($services, 'price'));
        [$due, $patient, $convenioPaid, $cobro, $folio] = $this->shares($study, round($catalog * self::IVA, 2));
        $invoice = $this->invoiceLabel($study);

        $lines = [];
        $studyTotals = ['due' => $due, 'patient_paid' => $patient, 'convenio_paid' => $convenioPaid];
        $given = array_fill_keys(array_keys($studyTotals), 0.0);
        $last = count($services) - 1;
        foreach ($services as $i => $service) {
            $weight = $catalog > 0 ? $service['price'] / $catalog : 1 / count($services);
            $split = [];
            foreach ($studyTotals as $k => $amount) {
                $split[$k] = $i === $last ? round($amount - $given[$k], 2) : round($amount * $weight, 2);
                $given[$k] += $split[$k];
            }
            $total = round($service['price'] * self::IVA, 2);

            $lines[] = [
                'study_id' => (int) $study->id,
                'date' => $study->study_date?->toDateString(),
                'patient' => $this->patientName($study),
                'payer' => $study->payer->name ?? '—',
                'service' => $service['name'],
                // Folio y fecha de la orden médica: el sistema todavía no los captura; la columna queda vacía.
                'order_folio' => null,
                'order_date' => null,
                'status' => $study->status?->label() ?? '—',
                'subtotal' => $service['price'],
                'iva' => round($total - $service['price'], 2),
                'total' => $total,
                'due' => $split['due'],
                'patient_paid' => $split['patient_paid'],
                'convenio_paid' => $split['convenio_paid'],
                'collected' => round($split['patient_paid'] + $split['convenio_paid'], 2),
                'cobro' => $cobro,
                'cobro_label' => self::COBRO_LABELS[$cobro],
                'receipt_folio' => $folio,
                'invoice' => $invoice,
            ];
        }

        return $lines;
    }

    /**
     * Reparto (c/IVA) de un estudio según sus cobros vigentes: por cobrar al convenio, pagado por el
     * paciente, cobrado al convenio, tipo de cobro y notas de venta.
     *
     * @return array{0: float, 1: float, 2: float, 3: string, 4: ?string}
     */
    private function shares(Study $study, float $catalogTotal): array
    {
        if ($study->payments->isEmpty()) {
            return [$catalogTotal, 0.0, 0.0, 'pendiente', null];
        }

        $convenio = 0.0;     // crédito convenio: por cobrar
        $convenioPaid = 0.0; // concentradora: ya cobrado al convenio
        $patient = 0.0;
        $concentradora = false;
        foreach ($study->payments as $payment) {
            $factor = $this->studyFactor($payment, (int) $study->id);
            $isConcentradora = $payment->invoices->contains(fn ($i) => $i->type === Invoice::TYPE_CONCENTRADORA && $i->status !== Invoice::STATUS_CANCELED);
            if ($isConcentradora) {
                $concentradora = true;
                $convenioPaid += (float) $payment->total * $factor;

                continue;
            }
            foreach (TenderBreakdown::lines($payment) as $line) {
                if ($line['method'] === PaymentMethod::CREDITO->value) {
                    $convenio += $line['amount'] * $factor;
                } elseif (CorteService::kindOf($line['method']) !== PaymentMethodKind::NO_COBRADO->value) {
                    $patient += $line['amount'] * $factor;
                }
            }
        }

        $cobro = $concentradora ? 'concentradora' : ($convenio > 0.004 ? 'credito' : 'pagado');
        $folios = $study->payments->pluck('receipt_folio')->filter()->implode(', ') ?: null;

        return [round($convenio, 2), round($patient, 2), round($convenioPaid, 2), $cobro, $folios];
    }

    /** Parte de un cobro que le toca a un estudio: por precio de catálogo (o partes iguales). */
    private function studyFactor(Payment $payment, int $studyId): float
    {
        $count = $payment->studies->count();
        if ($count <= 1) {
            return 1.0;
        }
        $catalog = $payment->studies->mapWithKeys(fn ($s) => [(int) $s->id => (float) $s->costs->sum('price')]);
        $sum = $catalog->sum();

        return $sum > 0 ? ($catalog[$studyId] ?? 0) / $sum : 1 / $count;
    }

    /** Factura viva (no cancelada) del estudio o de sus cobros: serie-folio o folio fiscal. */
    private function invoiceLabel(Study $study): ?string
    {
        $invoices = $study->invoices->concat($study->payments->flatMap->invoices)
            ->filter(fn ($i) => $i->status === Invoice::STATUS_STAMPED)
            ->unique('id');

        return $invoices->map(fn ($i) => trim(($i->series ?? '').' '.($i->folio ?? '')) ?: ($i->uuid ? substr($i->uuid, 0, 8) : '#'.$i->id))
            ->implode(', ') ?: null;
    }

    private function patientName(Study $study): string
    {
        $p = $study->patient;

        return $p ? (trim(implode(' ', array_filter([$p->paternal_last_name, $p->maternal_last_name, $p->first_name]))) ?: '—') : '—';
    }
}
