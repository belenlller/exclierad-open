<!DOCTYPE html>
{{--
    Etiquetas de las muestras de biopsia (100 × 50 mm, una por página, para impresora de etiquetas).
    QR con el código único de la muestra; dos identificadores del paciente (nombre y nacimiento); sede
    donde se tomó (nombre corto) y acento de la marca. Una muestra ANULADA se imprime tachada y con el
    sello ANULADA + motivo: no debe usarse. Sin membrete ni pie: no caben en la etiqueta.
--}}
@use('App\Models\BiopsyProcedure')
@use('App\Models\BiopsySpecimen')
@php
    $branch ??= null;
    $accent = brand('color_primary');
    $site = $branch?->displayShortName() ?: brand('clinic_short');
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Etiquetas {{ $procedure->folio }}</title>
    <style>
        @page { margin: 8px; }
        body { font-family: 'Helvetica', Arial, sans-serif; color: #111827; font-size: 8px; line-height: 1.25; margin: 0; }
        .label { width: 100%; border-collapse: collapse; page-break-after: always; }
        .label:last-child { page-break-after: auto; }
        .band { border-left: 3px solid {{ $accent }}; padding-left: 4px; }
        .code { font-family: 'Courier', monospace; font-size: 11px; font-weight: bold; }
        .clinic { font-size: 6.5px; color: #6b7280; text-transform: uppercase; letter-spacing: .3px; }
        .strong { font-weight: bold; }
        .voided td { color: #9ca3af; }
        .voided .code { text-decoration: line-through; }
        .void-stamp { border: 1.5px solid #be123c; color: #be123c; font-weight: bold; font-size: 10px; padding: 1px 4px; display: inline-block; margin-bottom: 2px; }
        .void-reason { color: #be123c; font-size: 7px; }
    </style>
</head>
<body>
    @foreach ($labels as $l)
        @php $sp = $l['specimen']; @endphp
        <table class="label{{ $sp->isVoided() ? ' voided' : '' }}">
            <tr>
                <td style="width: 78px; vertical-align: top;">
                    <img src="{{ $l['qr'] }}" width="74" height="74" alt="QR {{ $sp->code }}">
                </td>
                <td style="vertical-align: top;">
                    <div class="band">
                        @if ($sp->isVoided())
                            <div class="void-stamp">ANULADA: NO USAR</div>
                            <div class="void-reason">{{ $sp->void_reason }} · {{ $sp->voided_at->format('d/m/Y H:i') }}</div>
                        @endif
                        <div class="code">{{ $sp->code }}</div>
                        <div class="strong">{{ $patient->full_name }}</div>
                        <div>Nac. {{ $patient->birth_date?->format('d/m/Y') ?? 'N/D' }}</div>
                        <div>{{ $sp->site }} · <span class="strong">{{ BiopsyProcedure::LATERALITIES[$sp->laterality] ?? '' }}</span></div>
                        <div>{{ BiopsySpecimen::FIXATIVES[$sp->fixative] ?? $sp->fixative }}{{ $sp->cores ? ' · '.$sp->cores.' cil.' : '' }}</div>
                        <div>Toma: {{ $sp->collected_at->format('d/m/Y H:i') }} · Muestra {{ $sp->sequence }}</div>
                        <div class="clinic">{{ brand('clinic_short') }}{{ $site !== brand('clinic_short') ? ' · '.$site : '' }}</div>
                    </div>
                </td>
            </tr>
        </table>
    @endforeach
</body>
</html>
