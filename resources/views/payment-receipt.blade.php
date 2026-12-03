@php
    use Carbon\Carbon;

    // NOTA DE VENTA: ORIGINAL y COPIA en la misma hoja carta (como la del sistema anterior). Impresos v2:
    // membrete y pie comunes (resources/views/impresos/) con la marca de la SEDE del cobro; la identidad
    // fiscal la pone el EMISOR activo en Facturapi (razón social, RFC, domicilio, logotipo) y lo que falte
    // sale de la marca (PrintBrand::forCaja). Así cada instancia (la principal y la de hemodiálisis) imprime cada una lo suyo sin una
    // sola línea escrita a mano. Todas las cifras vienen ya calculadas server-side. Se imprime en el navegador.
    $money = fn ($v) => '$'.number_format((float) $v, 2, '.', ',');
    $tenders = $tenders ?? [];
    $doc = $doc ?? \App\Support\Impresos\PrintBrand::forCaja($payment->branch, $emisor ?? null);

    $patientName = $patient
        ? trim(implode(' ', array_filter([$patient->paternal_last_name, $patient->maternal_last_name])).', '.$patient->first_name, ' ,')
        : 'PÚBLICO EN GENERAL';
    $paidAt = Carbon::parse($payment->created_at)->format('d/m/Y H:i');
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Nota de Venta #{{ $payment->receipt_folio }} - {{ $doc->name() }}</title>
    @include('impresos.estilos-web', ['doc' => $doc, 'paper' => 'letter'])
    <style>
        .sheet { max-width: 780px; margin: 0 auto; }
        /* Cada copia ocupa media hoja carta; si trae muchos servicios, la copia pasa a la hoja siguiente. */
        .copy { min-height: 124mm; page-break-inside: avoid; break-inside: avoid; padding: 2mm 0; }
        .cut { border-top: 1px dashed #9ca3af; margin: 3mm 0; text-align: center; font-size: 8px; color: #9ca3af; letter-spacing: 2px; line-height: 0; }
        .cut span { background: #fff; padding: 0 8px; }
        .copy-label { font-size: 8.5px; font-weight: 800; letter-spacing: 2px; color: {{ $doc->accent() }}; text-align: right; margin: 2px 0 6px; }

        .datos { width: 100%; margin-bottom: 8px; }
        .datos td { width: 33%; padding: 0 6px 4px 0; vertical-align: top; }
        .campo { border-bottom: 1px solid #e5e7eb; padding: 1px 2px 3px; }
        .campo .lbl { font-size: 7.5px; text-transform: uppercase; letter-spacing: .5px; color: #6b7280; font-weight: 700; }
        .campo .val { font-size: 10.5px; font-weight: 600; }

        .items th { background: {{ $doc->accent() }}; color: #fff; border-color: {{ $doc->accent() }}; }
        .items td { border-left: 0; border-right: 0; }
        .pagos th { font-size: 7.5px; }
        .bottom { width: 100%; }
        .bottom td { vertical-align: top; }
        .tot { width: 230px; }
        .tot .row { padding: 1px 4px; color: #4b5563; }
        .tot .row td { padding: 1px 4px; }
        .tot .grand td { border-top: 2px solid {{ $doc->accent() }}; padding-top: 3px; font-size: 13px; font-weight: 800; color: #111827; }
        .extra { margin-top: 5px; font-size: 9px; color: #4b5563; }
        .nota-pie { margin-top: 6px; border-top: 1px solid #e5e7eb; padding-top: 3px; font-size: 7.5px; color: #6b7280; text-align: center; }
    </style>
</head>
<body>
    <div class="sheet">
        <div class="toolbar no-print">
            <button type="button" class="btn-print" data-imprimir>Imprimir nota (original y copia)</button>
        </div>

        @foreach (['ORIGINAL', 'COPIA'] as $copy)
        @if (! $loop->first)
            <div class="cut"><span>CORTE</span></div>
        @endif
        <div class="copy">
            <!-- Membrete de la sede / emisor -->
            <div class="membrete">
                @include('impresos.membrete', [
                    'doc' => $doc,
                    'web' => true,
                    'docType' => 'Nota de venta',
                    'docMeta' => [
                        'Folio <b>No. '.e($payment->receipt_folio).'</b>',
                        'Fecha '.$paidAt,
                        'Unidad: '.e($payment->branch?->name ?? '—'),
                        ...($payment->billing_folio ? ['Factura '.e($payment->billing_folio)] : []),
                    ],
                    'emitidoAt' => $emitidoAt ?? now(),
                ])
            </div>
            <div class="copy-label">{{ $copy }}</div>

            @if($payment->isCancelled())
                <div class="banner danger">COBRO CANCELADO el {{ $payment->cancelled_at->format('d/m/Y H:i') }} · {{ $payment->cancel_reason }}</div>
            @endif
            @if($payment->is_drill)
                <div class="banner info">SIMULACRO · cobro de capacitación, no cuenta en el corte</div>
            @endif

            <!-- Quién paga, paciente y médico -->
            <table class="datos">
                <tr>
                    <td><div class="campo"><div class="lbl">Nombre (quien paga)</div><div class="val">{{ $payerName ?? $patientName }}</div></div></td>
                    <td><div class="campo"><div class="lbl">Teléfono</div><div class="val num" style="text-align:left">{{ $payerPhone ?: '—' }}</div></div></td>
                    <td><div class="campo"><div class="lbl">Paciente</div><div class="val">{{ $patientName }}</div></div></td>
                </tr>
                <tr>
                    <td><div class="campo"><div class="lbl">Médico tratante</div><div class="val">{{ $referringDoctor?->name ?? '—' }}</div></div></td>
                    <td><div class="campo"><div class="lbl">Convenio</div><div class="val">{{ $convenio ?? '—' }}</div></div></td>
                    <td><div class="campo"><div class="lbl">Atendió</div><div class="val">{{ $payment->collectedBy?->name ?? '—' }}</div></div></td>
                </tr>
            </table>

            <!-- Conceptos -->
            <table class="grid items">
                <thead><tr><th>Descripción</th><th class="num">P. Unit.</th><th style="text-align:center">Cant.</th><th class="num">Importe</th></tr></thead>
                <tbody>
                    @forelse($lines as $line)
                        <tr>
                            <td>{{ $line['concept'] }}</td>
                            <td class="num">{{ $money($line['unit_price']) }}</td>
                            <td style="text-align:center">{{ $line['quantity'] }}</td>
                            <td class="num">{{ $money($line['amount']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="muted" style="text-align:center;">Sin servicios registrados.</td></tr>
                    @endforelse
                </tbody>
            </table>

            <!-- Forma de pago (qué ampara cada una) y totales -->
            <table class="bottom">
                <tr>
                    <td style="padding-right:16px;">
                        <table class="grid pagos">
                            <thead><tr><th>Forma de pago</th><th>Ampara</th><th class="num">Monto</th></tr></thead>
                            <tbody>
                                @forelse($tenders as $tn)
                                    <tr>
                                        <td>
                                            {{ $tn['label'] }}
                                            @if($tn['card_last4'] || $tn['card_bank'] || $tn['reference'])
                                                <div class="small muted">{{ trim(($tn['card_last4'] ? '•••• '.$tn['card_last4'].' ' : '').($tn['card_bank'] ?? '').($tn['reference'] ? ' Ref. '.$tn['reference'] : '')) }}</div>
                                            @endif
                                        </td>
                                        <td>{{ implode(', ', $tn['covers']) }}</td>
                                        <td class="num">{{ $money($tn['amount']) }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="3">—</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                        <div class="extra">
                            Factura: {{ $intentLabel ?? 'Sin factura' }}
                            @if($payment->discountApprovedBy) · Descuento aprobado por {{ $payment->discountApprovedBy->name }}@endif
                            @if(($loyalty['has'] ?? false))
                                <br>Cliente frecuente: Pagado con puntos {{ number_format($loyalty['redeemed'], 2) }} pts · ganados {{ number_format($loyalty['earned'], 2) }} pts · saldo {{ number_format($loyalty['balance'], 2) }} pts
                            @endif
                            @if($payment->notes)<br>Observaciones: {{ $payment->notes }}@endif
                        </div>
                    </td>
                    <td class="tot">
                        <table style="width:100%">
                            <tr class="row"><td>Subtotal</td><td class="num">{{ $money($grossSubtotal) }}</td></tr>
                            <tr class="row"><td>Descuento</td><td class="num">{{ $discount > 0 ? '-'.$money($discount) : $money(0) }}</td></tr>
                            <tr class="row"><td>IVA (16%)</td><td class="num">{{ $money($tax) }}</td></tr>
                            <tr class="row grand"><td>TOTAL</td><td class="num">{{ $money($total) }}</td></tr>
                            @if($payment->amount_tendered !== null)
                                <tr class="row"><td>Recibí</td><td class="num">{{ $money($payment->amount_tendered) }}</td></tr>
                                <tr class="row"><td>Cambio</td><td class="num">{{ $money($payment->change_given ?? 0) }}</td></tr>
                            @endif
                        </table>
                    </td>
                </tr>
            </table>

            <div class="pie">
                @include('impresos.pie', [
                    'doc' => $doc,
                    'qr' => null,
                    'clinical' => false, // nota de venta: no es documento clínico (sin leyenda clínica)
                    'extra' => ['Documento informativo de cobro; no es un comprobante fiscal (CFDI). Para factura solicite su comprobante con RFC y uso CFDI.'],
                    'folioLine' => 'Nota de venta '.$payment->receipt_folio.' · '.($copy === 'ORIGINAL' ? 'Original: cliente' : 'Copia: caja'),
                ])
            </div>
        </div>
        @endforeach
    </div>
    @include('impresos.acciones-web')
</body>
</html>
