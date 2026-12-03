<!DOCTYPE html>
{{--
    Reporte por convenio (App\Domain\Reports\ConvenioReportService) en carta horizontal. Impresos v2:
    membrete, pie y estilos comunes (marca de la sede filtrada o de la instancia).
    Vista «por cobrar»: lo que se le factura al convenio (no cobrado en caja, sin cancelados).
    Vista «cobrado»: lo que sí se cobró de sus estudios. Una sección por convenio con subtotal.
--}}
@php
    use App\Domain\Reports\ConvenioReportService;

    $doc = $doc ?? \App\Support\Impresos\PrintBrand::for($branchModel ?? null);
    $money = fn ($v) => '$'.number_format((float) $v, 2);
    $cobrado = $report['view'] === ConvenioReportService::VIEW_COBRADO;
    $groups = collect($report['lines'])->groupBy('payer');
    $byPayer = collect($report['byPayer'])->keyBy('payer');
    $fmt = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : '';
    $t = $report['totals'];
    $period = 'Periodo: '.$fmt($report['period']['from']).' a '.$fmt($report['period']['to']);
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Reporte por convenio</title>
    @include('impresos.estilos', ['doc' => $doc, 'headH' => 120, 'footH' => 80, 'base' => 8.5])
    <style>
        .grid td, .grid th { padding: 3px 5px; }
        .num { font-family: 'Courier', monospace; }
    </style>
</head>
<body>
    <div id="membrete">
        @include('impresos.membrete', [
            'doc' => $doc,
            'docType' => 'Reporte por convenio · '.ConvenioReportService::viewLabel($report['view']),
            'docMeta' => [$report['payer']['name'] ?? 'Todos los convenios', $period.($branch ? ' · '.$branch : '')],
            'emitidoAt' => $emitidoAt ?? now(),
        ])
    </div>
    <div id="pie">
        @include('impresos.pie', [
            'doc' => $doc,
            'extra' => ['Contiene datos personales sensibles (LFPDPPP): uso exclusivo para la facturación del convenio.'],
            'folioLine' => $period,
        ])
    </div>

    <div class="section">Resumen</div>
    <table class="grid">
        <tr>
            <th>Convenio</th><th class="num">Estudios</th><th class="num">Servicios</th>
            @if ($cobrado)
                <th class="num">Cobrado al paciente</th><th class="num">Cobrado al convenio</th><th class="num">Total cobrado</th>
            @else
                <th class="num">Por cobrar s/IVA</th><th class="num">IVA</th><th class="num">Por cobrar c/IVA</th>
                <th class="num">Sin cobro</th><th class="num">Crédito convenio</th>
            @endif
            <th class="num">Facturado</th>
        </tr>
        @foreach ([...$report['byPayer'], ['payer' => 'Total'] + $t] as $p)
            <tr @class(['total' => $p['payer'] === 'Total' && $loop->last])>
                <td>{{ $p['payer'] }}</td><td class="num">{{ $p['studies'] }}</td><td class="num">{{ $p['lines'] }}</td>
                @if ($cobrado)
                    <td class="num">{{ $money($p['patient_paid']) }}</td><td class="num">{{ $money($p['convenio_paid']) }}</td>
                    <td class="num">{{ $money($p['collected']) }}</td>
                @else
                    <td class="num">{{ $money($p['due_subtotal']) }}</td><td class="num">{{ $money($p['due_iva']) }}</td>
                    <td class="num">{{ $money($p['due']) }}</td><td class="num">{{ $money($p['pending']) }}</td>
                    <td class="num">{{ $money($p['credit']) }}</td>
                @endif
                <td class="num">{{ $money($p['invoiced']) }}</td>
            </tr>
        @endforeach
    </table>

    @forelse ($groups as $payer => $lines)
        <div class="section">{{ $payer }}</div>
        <table class="grid">
            <tr>
                <th>Fecha</th><th>Estudio</th><th>Paciente</th><th>Servicio</th><th>Orden médica</th><th>Estado</th>
                <th class="num">Precio c/IVA</th>
                @if ($cobrado)
                    <th class="num">Paciente</th><th class="num">Convenio</th><th class="num">Cobrado</th>
                @else
                    <th class="num">Por cobrar</th>
                @endif
                <th>Cobro</th><th>Factura</th>
            </tr>
            @foreach ($lines as $l)
                <tr>
                    <td class="mono">{{ $fmt($l['date']) }}</td>
                    <td class="mono">{{ $l['study_id'] }}</td>
                    <td>{{ $l['patient'] }}</td>
                    <td>{{ $l['service'] }}</td>
                    <td>{{ $l['order_folio'] ?? '' }}@if ($l['order_date'])<span class="muted"> · {{ $l['order_date'] }}</span>@endif</td>
                    <td>{{ $l['status'] }}</td>
                    <td class="num">{{ $money($l['total']) }}</td>
                    @if ($cobrado)
                        <td class="num">{{ $money($l['patient_paid']) }}</td>
                        <td class="num">{{ $money($l['convenio_paid']) }}</td>
                        <td class="num">{{ $money($l['collected']) }}</td>
                    @else
                        <td class="num">{{ $money($l['due']) }}</td>
                    @endif
                    <td>{{ $l['cobro_label'] }}@if ($l['receipt_folio'])<span class="muted"> · nota {{ $l['receipt_folio'] }}</span>@endif</td>
                    <td class="mono">{{ $l['invoice'] ?? '' }}</td>
                </tr>
            @endforeach
            @php $p = $byPayer[$payer] ?? null; @endphp
            @if ($p)
                <tr class="subtotal">
                    <td colspan="6">Subtotal {{ $payer }} · {{ $p['studies'] }} estudios</td>
                    <td class="num">{{ $money($p['total']) }}</td>
                    @if ($cobrado)
                        <td class="num">{{ $money($p['patient_paid']) }}</td><td class="num">{{ $money($p['convenio_paid']) }}</td>
                        <td class="num">{{ $money($p['collected']) }}</td>
                    @else
                        <td class="num">{{ $money($p['due']) }}</td>
                    @endif
                    <td colspan="2"></td>
                </tr>
            @endif
        </table>
    @empty
        <p class="muted">{{ $cobrado ? 'Nada cobrado de estudios del convenio en el periodo.' : 'Nada por cobrar al convenio en el periodo.' }}</p>
    @endforelse

    <table class="signatures">
        <tr>
            <td><div class="sign-space"></div><div class="sign-line"></div><p class="sign-meta">Elaboró</p></td>
            <td><div class="sign-space"></div><div class="sign-line"></div><p class="sign-meta">Revisó (administración)</p></td>
        </tr>
    </table>
</body>
</html>
