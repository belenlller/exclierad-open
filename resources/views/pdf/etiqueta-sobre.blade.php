<!DOCTYPE html>
{{--
    Etiqueta del sobre de resultados (PA-08), 100 × 50 mm, para la impresora de
    etiquetas. Marca de la sede (PrintBrand); fecha, paciente, estudio(s) y convenio. Sin membrete ni pie.
--}}
@php
    $logo = $doc->logo();
    $accent = $doc->accent();
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Sobre {{ $study->id }}</title>
    <style>
        @page { margin: 8px 10px; }
        body { font-family: 'Helvetica', Arial, sans-serif; color: #111827; font-size: 8.5px; line-height: 1.35; margin: 0; }
        .logo { height: 30px; }
        .name { font-size: 11px; font-weight: bold; color: {{ $accent }}; }
        .rule { border-top: 2px solid {{ $accent }}; margin: 4px 0 5px; }
        .k { color: #6b7280; font-size: 6.5px; text-transform: uppercase; letter-spacing: .3px; }
        .v { font-weight: bold; }
        .branch { font-size: 6.5px; color: #6b7280; text-transform: uppercase; letter-spacing: .3px; text-align: right; }
    </style>
</head>
<body>
    <table width="100%">
        <tr>
            <td style="vertical-align: middle;">
                @if ($logo)<img src="{{ $logo }}" class="logo" alt="{{ $doc->name() }}">@else<span class="name">{{ $doc->name() }}</span>@endif
            </td>
            <td class="branch" style="vertical-align: middle;">{{ $doc->branchLabel() }}</td>
        </tr>
    </table>
    <div class="rule"></div>
    <table width="100%">
        <tr><td class="k" width="26%">Fecha</td><td class="v">{{ $study->study_date->format('d/m/Y') }}</td></tr>
        <tr><td class="k">Paciente</td><td class="v">{{ mb_strtoupper($patient->full_name) }}</td></tr>
        <tr><td class="k">Estudio</td><td>{{ $services }}</td></tr>
        @if ($study->payer)<tr><td class="k">Convenio</td><td>{{ $study->payer->name }}</td></tr>@endif
        <tr><td class="k">Folio</td><td>Estudio #{{ $study->id }} · Exp. {{ $patient->id }}</td></tr>
    </table>
</body>
</html>
