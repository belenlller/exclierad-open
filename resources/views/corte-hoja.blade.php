@php
    // HOJA DEL CORTE DEL DÍA para imprimir y firmar.
    // Números del motor del corte (CorteService). Impresos v2: membrete y pie comunes con la marca de la
    // unidad del cajero (o de la instancia) y la identidad fiscal del emisor (PrintBrand::forCaja).
    $money = fn ($v) => '$'.number_format((float) $v, 2, '.', ',');
    $t = $report['totals'];
    $doc = $doc ?? \App\Support\Impresos\PrintBrand::forCaja($branch ?? null);
    $dateLabel = $date->copy()->locale('es')->translatedFormat('j \d\e F \d\e Y');
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Corte del día {{ $date->format('d/m/Y') }} - {{ $who }}</title>
    @include('impresos.estilos-web', ['doc' => $doc, 'paper' => 'letter landscape'])
    <style>
        body { font-size: 10px; }
        .grid th { background: {{ $doc->accent() }}; color: #fff; border-color: {{ $doc->accent() }}; }
        .blocks { width: 100%; margin: 10px 0; border-spacing: 8px 0; border-collapse: separate; margin-left: -8px; }
        .block { border: 1px solid #e5e7eb; border-radius: 6px; padding: 5px 8px; vertical-align: top; }
        .block .lbl { font-size: 7.5px; text-transform: uppercase; letter-spacing: .5px; color: #6b7280; font-weight: 700; }
        .block .val { font-size: 13px; font-weight: 800; color: #111827; }
        .ok { color: #047857; } .bad { color: #be123c; }
    </style>
</head>
<body>
    <div class="toolbar no-print"><button type="button" class="btn-print" data-imprimir>Imprimir corte</button></div>

    <div class="membrete">
        @include('impresos.membrete', [
            'doc' => $doc,
            'web' => true,
            'docType' => 'Corte del día '.$dateLabel,
            'docMeta' => [
                e($who).' · '.($cut ? 'Cerrado '.$cut->closed_at?->format('d/m/Y H:i') : 'Abierto'),
                'Impreso por '.e($printedBy),
            ],
            'emitidoAt' => $emitidoAt ?? now(),
        ])
    </div>

    <table class="grid">
        <thead>
            <tr>
                <th>Venta</th><th>Hora</th><th>Forma de pago</th><th>Nombre</th><th>{{ \App\Support\Terms::text('corte.col_estudio', 'Estudio') }}</th>
                <th class="num">Efectivo</th><th class="num">Tarjeta</th><th class="num">Cheque / transf.</th>
                <th class="num">No cobrado</th><th class="num">Desc.</th><th class="num">Total</th><th>Obser.</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $r)
                <tr>
                    <td class="mono">{{ $r['receipt_folio'] }}</td>
                    <td class="mono">{{ $r['time'] }}</td>
                    <td>
                        {{ implode(' + ', array_map(fn ($tn) => $tn['label'], $r['tenders'])) }}
                        @foreach($r['tenders'] as $tn)
                            @if($tn['card_last4'] || $tn['card_bank'])<div class="small muted">{{ trim(($tn['card_last4'] ? '•••• '.$tn['card_last4'].' ' : '').($tn['card_bank'] ?? '')) }}</div>@endif
                        @endforeach
                    </td>
                    <td>{{ $r['patient'] }}<div class="small muted">{{ $r['payer'] }}</div></td>
                    <td>{{ $r['services'] }}</td>
                    <td class="num">{{ $r['cols']['efectivo'] ? $money($r['cols']['efectivo']) : '' }}</td>
                    <td class="num">{{ $r['cols']['tarjeta'] ? $money($r['cols']['tarjeta']) : '' }}</td>
                    <td class="num">{{ $r['cols']['otros_banco'] ? $money($r['cols']['otros_banco']) : '' }}</td>
                    <td class="num">{{ $r['cols']['no_cobrado'] ? $money($r['cols']['no_cobrado']) : '' }}</td>
                    <td class="num">{{ $r['discount'] > 0 ? $money($r['discount']) : '' }}</td>
                    <td class="num">{{ $money($r['total']) }}</td>
                    <td class="small">{{ $r['notes'] }}{{ $r['billing_folio'] ? ' Fact. '.$r['billing_folio'] : '' }}</td>
                </tr>
            @empty
                <tr><td colspan="12" class="small muted" style="text-align:center">Sin cobros en el día.</td></tr>
            @endforelse
            <tr class="total">
                <td colspan="5">TOTAL · {{ $t['payments'] }} cobros</td>
                <td class="num">{{ $money($sums['efectivo']) }}</td>
                <td class="num">{{ $money($sums['tarjeta']) }}</td>
                <td class="num">{{ $money($sums['otros_banco']) }}</td>
                <td class="num">{{ $money($sums['no_cobrado']) }}</td>
                <td class="num">{{ $money($sums['descuento']) }}</td>
                <td class="num">{{ $money($t['pagados']) }}</td>
                <td></td>
            </tr>
        </tbody>
    </table>

    <table class="blocks">
        <tr>
            <td class="block"><div class="lbl">Entregado (efectivo recibido)</div><div class="val">{{ $money($sums['entregado']) }}</div></td>
            <td class="block"><div class="lbl">Cambio</div><div class="val">{{ $money($sums['cambio']) }}</div></td>
            <td class="block"><div class="lbl">Caja (efectivo neto)</div><div class="val">{{ $money($t['caja']) }}</div></td>
            <td class="block"><div class="lbl">Banco</div><div class="val">{{ $money($t['banco']) }}</div></td>
            <td class="block"><div class="lbl">No cobrado</div><div class="val">{{ $money($t['no_cobrado']) }}</div></td>
            <td class="block">
                <div class="lbl">Pagados</div>
                <div class="val">{{ $money($t['pagados']) }}</div>
                <div class="{{ $t['cuadra'] ? 'ok' : 'bad' }}" style="font-weight:700">{{ $t['cuadra'] ? 'Cuadra' : 'No cuadra · diferencia '.$money($t['diferencia']) }}</div>
            </td>
        </tr>
    </table>

    @if(count($report['cancelled'] ?? []))
        <div class="section">Cancelados (no cuentan)</div>
        <table class="grid">
            <tbody>
                @foreach($report['cancelled'] as $c)
                    <tr>
                        <td style="width:60px" class="mono">{{ $c['receipt_folio'] }}</td><td>{{ $c['patient'] }} · {{ $c['services'] }}</td>
                        <td>Motivo: {{ $c['cancel_reason'] }} · canceló {{ $c['cancelled_by'] }} · autorizó {{ $c['cancel_authorized_by'] }}</td>
                        <td class="num">{{ $money($c['total']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if(count($report['drills'] ?? []))
        <p class="small muted">Simulacros (no cuentan): {{ count($report['drills']) }} por {{ $money($t['drills_total']) }}.</p>
    @endif

    <table class="signatures">
        <tr>
            <td><div class="sign-space"></div><div class="sign-line"></div><p class="sign-meta">Entrega: {{ $who }}</p></td>
            <td><div class="sign-space"></div><div class="sign-line"></div><p class="sign-meta">Recibe (supervisor de caja)</p></td>
        </tr>
    </table>

    <div class="pie">
        @include('impresos.pie', ['doc' => $doc, 'qr' => null, 'clinical' => false, 'folioLine' => 'Corte del '.$date->format('d/m/Y').' · '.$who])
    </div>
    {{-- MF-05: sin impresión automática; el botón «Imprimir corte» (no sale en papel) la lanza. --}}
    @include('impresos.acciones-web')
</body>
</html>
