<!DOCTYPE html>
{{--
    Etiqueta de admisión (cédula 98), 100 × 50 mm: paciente, expediente, edad y sexo, estudio(s), fecha, sala
    y folio, para identificar tubos, sobres y placas desde la llegada. Una hoja por copia (protocolo).
--}}
@php
    $accent = $doc->accent();
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Etiqueta {{ $study->id }}</title>
    <style>
        @page { margin: 8px 10px; }
        body { font-family: 'Helvetica', Arial, sans-serif; color: #111827; font-size: 8.5px; line-height: 1.35; margin: 0; }
        .page { page-break-after: always; }
        .page:last-child { page-break-after: auto; }
        .name { font-size: 11px; font-weight: bold; }
        .rule { border-top: 2px solid {{ $accent }}; margin: 3px 0 4px; }
        .k { color: #6b7280; font-size: 6.5px; text-transform: uppercase; letter-spacing: .3px; }
        .v { font-weight: bold; }
        .urg { color: #be123c; font-weight: bold; font-size: 9px; }
        .center { font-size: 6.5px; color: #6b7280; text-transform: uppercase; text-align: right; }
    </style>
</head>
<body>
@for ($i = 0; $i < $copies; $i++)
    <div class="page">
        <table width="100%">
            <tr>
                <td class="name">{{ mb_strtoupper($patient->full_name) }}</td>
                <td class="center">{{ $doc->name() }}</td>
            </tr>
        </table>
        <div class="rule"></div>
        <table width="100%">
            <tr><td class="k" width="24%">Expediente</td><td class="v">{{ $patient->id }} · {{ $patient->age }} años · {{ $patient->gender }}</td></tr>
            <tr><td class="k">Nacimiento</td><td>{{ $patient->birth_date?->format('d/m/Y') }}@if ($patient->is_unidentified) (estimada)@endif</td></tr>
            <tr><td class="k">Estudio</td><td>{{ $services }}</td></tr>
            <tr><td class="k">Fecha</td><td>{{ ($study->admitted_at ?? $study->study_date)->format('d/m/Y H:i') }}@if ($study->equipment) · Sala {{ $study->equipment->code ?: $study->equipment->name }}@endif</td></tr>
            <tr><td class="k">Folio</td><td class="v">Estudio #{{ $study->id }}</td></tr>
        </table>
        @if ($study->priority === 'urgente')<div class="urg">URGENTE</div>@endif
        @isset($barcode)
            {{-- Matriz 2, renglón 41: el lector de la lista de trabajo lo busca como «EST-<folio>». --}}
            <div style="margin-top:2px"><img src="{{ $barcode }}" alt="EST-{{ $study->id }}" style="height:20px;width:150px"> <span class="k">EST-{{ $study->id }}</span></div>
        @endisset
    </div>
@endfor
</body>
</html>
