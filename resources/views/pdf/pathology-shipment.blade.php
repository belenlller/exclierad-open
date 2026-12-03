<!DOCTYPE html>
{{--
    Hoja de envío a patología (dompdf, carta vertical). Impresos v2: membrete, pie y estilos comunes con la
    marca de la SEDE del estudio. Datos del paciente y clínicos que el patólogo necesita, relación de
    muestras con su código y fijador, y bloque de acuse de recepción del laboratorio. Una muestra anulada
    después del envío aparece tachada con ANULADA y su motivo (el laboratorio no la procesa).
--}}
@use('App\Models\BiopsyProcedure')
@use('App\Models\BiopsySpecimen')
@php
    $doc = $doc ?? \App\Support\Impresos\PrintBrand::for($study->branch);
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Hoja de envío {{ $shipment->folio }}</title>
    @include('impresos.estilos', ['doc' => $doc, 'headH' => 150, 'footH' => 96])
</head>
<body>
    <div id="membrete">
        @include('impresos.membrete', [
            'doc' => $doc,
            'docType' => 'Hoja de envío a patología',
            'docMeta' => ['Folio '.$shipment->folio.' · Caso '.$procedure->folio, 'Enviado el '.$shipment->sent_at->format('d/m/Y H:i')],
            'emitidoAt' => $emitidoAt ?? now(),
        ])
    </div>
    <div id="pie">
        @include('impresos.pie', [
            'doc' => $doc,
            'qr' => null,
            'extra' => ['Contiene datos personales sensibles (LFPDPPP): uso exclusivo para diagnóstico.'],
            'folioLine' => 'Folio '.$shipment->folio.' · Estudio #'.$study->id,
        ])
    </div>

    <table class="grid">
        <tr>
            <td width="18%"><span class="label">Laboratorio</span></td>
            <td width="52%"><strong>{{ $shipment->lab->name }}</strong>{{ $shipment->lab->address ? ', '.$shipment->lab->address : '' }}</td>
            <td width="30%" rowspan="3" style="text-align:center; vertical-align:middle;">
                <img src="{{ $qr }}" width="84" height="84" alt="QR {{ $shipment->folio }}"><br>
                <span class="mono">{{ $shipment->folio }}</span>
            </td>
        </tr>
        <tr>
            <td><span class="label">Paciente</span></td>
            <td><strong>{{ $patient->full_name }}</strong> · Nac. {{ $patient->birth_date?->format('d/m/Y') ?? 'N/D' }} · {{ $patient->gender ?? '' }}</td>
        </tr>
        <tr>
            <td><span class="label">Médico que envía</span></td>
            <td>{{ $study->doctor?->name ?? 'A quien corresponda' }}</td>
        </tr>
    </table>

    <div class="section">Datos clínicos</div>
    <table class="grid">
        <tr>
            <td width="22%"><span class="label">Procedimiento</span></td>
            <td>{{ $study->studyTypes->firstWhere('is_interventional', true)?->name ?? $study->studyTypes->first()?->name }}
                · {{ ($procedure->performed_at ?? $study->study_date)?->format('d/m/Y') }}</td>
        </tr>
        <tr>
            <td><span class="label">Lesión / lateralidad</span></td>
            <td>{{ BiopsyProcedure::ORGANS[$procedure->target_organ] ?? '' }}, {{ $procedure->target_site }} · <strong>{{ BiopsyProcedure::LATERALITIES[$procedure->laterality] ?? '' }}</strong></td>
        </tr>
        <tr>
            <td><span class="label">Indicación</span></td>
            <td>{{ $procedure->indication }}</td>
        </tr>
        <tr>
            <td><span class="label">Clasificación por imagen</span></td>
            <td>{{ $procedure->prior_classification_system ? $procedure->prior_classification_system.' '.$procedure->prior_classification : 'No aplica' }}</td>
        </tr>
    </table>

    @php $voided = $shipment->specimens->filter->isVoided(); @endphp
    <div class="section">Muestras enviadas ({{ $shipment->specimens->count() - $voided->count() }}){{ $voided->isNotEmpty() ? ' · '.$voided->count().' anulada(s)' : '' }}</div>
    <table class="grid">
        <tr><th>Código</th><th>Sitio</th><th>Lateralidad</th><th>Fijador</th><th>Cilindros</th><th>Toma</th></tr>
        @foreach ($shipment->specimens as $sp)
            <tr @if ($sp->isVoided()) style="color:#9ca3af;" @endif>
                <td class="mono">@if ($sp->isVoided())<s>{{ $sp->code }}</s>@else{{ $sp->code }}@endif</td>
                <td>
                    {{ $sp->site }}{{ $sp->description ? ': '.$sp->description : '' }}
                    @if ($sp->isVoided())
                        <br><span style="color:#be123c; font-weight:bold;">ANULADA</span>
                        <span style="color:#be123c;">{{ $sp->void_reason }} ({{ $sp->voided_at->format('d/m/Y H:i') }})</span>
                    @endif
                </td>
                <td>{{ BiopsyProcedure::LATERALITIES[$sp->laterality] ?? '—' }}</td>
                <td>{{ BiopsySpecimen::FIXATIVES[$sp->fixative] ?? $sp->fixative }}</td>
                <td>{{ $sp->cores ?? '—' }}</td>
                <td>{{ $sp->collected_at->format('d/m/Y H:i') }}</td>
            </tr>
        @endforeach
    </table>

    @if ($shipment->courier || $shipment->notes)
        <p><span class="label">Mensajería</span> {{ $shipment->courier ?? '—' }} &nbsp; <span class="label">Notas</span> {{ $shipment->notes ?? '—' }}</p>
    @endif

    <table class="signatures">
        <tr>
            <td>
                <div class="sign-space"></div>
                <div class="sign-line"></div>
                <p class="sign-name">{{ $shipment->sender?->name ?? '' }}</p>
                <p class="sign-meta">Entrega · {{ $shipment->sent_at->format('d/m/Y H:i') }}</p>
            </td>
            <td>
                <div class="sign-space"></div>
                <div class="sign-line"></div>
                <p class="sign-name">{{ $shipment->received_by_name ?? '&nbsp;' }}</p>
                <p class="sign-meta">Recibe (laboratorio) · {{ $shipment->received_at ? $shipment->received_at->format('d/m/Y H:i') : 'Fecha y hora: ____________' }}</p>
            </td>
        </tr>
    </table>
</body>
</html>
