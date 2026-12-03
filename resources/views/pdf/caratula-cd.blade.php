<!DOCTYPE html>
{{--
    Carátula del CD de imágenes (PA-08), 120 × 120 mm: inserto de la caja.
    Marca y contacto de la sede (PrintBrand); paciente, estudio(s), fecha, médico que interpreta y médico
    que envía. Sin membrete ni pie comunes: no caben.
--}}
@php
    $logo = $doc->logo();
    $accent = $doc->accent();
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>CD {{ $study->id }}</title>
    <style>
        @page { margin: 18px; }
        body { font-family: 'Helvetica', Arial, sans-serif; color: #111827; font-size: 9px; line-height: 1.4; margin: 0; text-align: center; }
        .logo { height: 54px; }
        .name { font-size: 15px; font-weight: bold; color: {{ $accent }}; }
        .contact { font-size: 7px; color: #4b5563; margin-top: 4px; }
        .rule { border-top: 2px solid {{ $accent }}; margin: 10px auto; width: 70%; }
        .k { color: #6b7280; font-size: 7px; text-transform: uppercase; letter-spacing: .5px; margin-top: 7px; }
        .v { font-size: 10.5px; font-weight: bold; }
        .foot { position: fixed; bottom: 0; left: 0; right: 0; font-size: 6.5px; color: #6b7280; }
    </style>
</head>
<body>
    @if ($logo)<img src="{{ $logo }}" class="logo" alt="{{ $doc->name() }}">@else<div class="name">{{ $doc->name() }}</div>@endif
    @if ($doc->branchLabel() !== '')<div class="contact"><b>{{ $doc->branchLabel() }}</b></div>@endif
    @if ($doc->contactLines() !== [])<div class="contact">{{ implode(' · ', $doc->contactLines()) }}</div>@endif
    <div class="rule"></div>

    <div class="k">Paciente</div>
    <div class="v">{{ mb_strtoupper($patient->full_name) }}</div>
    <div class="k">Estudio</div>
    <div class="v">{{ mb_strtoupper($services) }}</div>
    <div class="k">Fecha</div>
    <div class="v">{{ $study->study_date->format('d/m/Y') }}</div>
    @if ($study->radiologist)
        <div class="k">Médico que interpreta</div>
        <div>{{ $study->radiologist->name }}</div>
    @endif
    <div class="k">Médico que envía</div>
    <div>{{ $study->doctor?->name ?: 'A quien corresponda' }}</div>

    <div class="foot">Estudio #{{ $study->id }} · Expediente {{ $patient->id }} · Contiene datos personales sensibles (LFPDPPP).</div>
</body>
</html>
