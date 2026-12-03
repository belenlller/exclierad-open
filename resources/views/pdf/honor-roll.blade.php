<!DOCTYPE html>
{{--
    Cuadro de Honor — diploma del Hospital Escuela (Residentes Aplicados). Renderizado con dompdf
    (A4 horizontal, layout con tablas). Reconoce los LOGROS del residente (los anti-logros NUNCA
    aparecen). Firmable por el titular del programa y el director del hospital. Impresos v2: logotipo,
    acento y datos del centro desde la marca (PrintBrand), nunca un color o nombre escrito a mano.
--}}
@php
    $doc = $doc ?? \App\Support\Impresos\PrintBrand::for();
    $accent = $doc->accent();
    $user = $profile->user;
    $logoPath = $doc->logo();
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Cuadro de Honor · {{ $user?->name }}</title>
    <style>
        @page { margin: 0; }
        body { font-family:'Helvetica',Arial,sans-serif; color:#1f2937; margin:0; }
        .frame { margin:18px; border:3px solid {{ $accent }}; padding:0; }
        .frame-inner { border:1px solid {{ $accent }}; margin:6px; padding:26px 40px; }
        .eyebrow { text-align:center; font-size:11px; letter-spacing:3px; color:#4b5563; text-transform:uppercase; }
        .title { text-align:center; font-size:34px; font-weight:bold; color:{{ $accent }}; margin:6px 0 2px; letter-spacing:1px; }
        .subtitle { text-align:center; font-size:13px; color:#4b5563; margin-bottom:18px; }
        .awardee { text-align:center; font-size:26px; font-weight:bold; color:#111827; margin:10px 0 2px; }
        .awardee-line { width:340px; height:2px; background:{{ $accent }}; margin:0 auto 8px; }
        .meta { text-align:center; font-size:12px; color:#4b5563; margin-bottom:16px; }
        .stats { width:100%; border-collapse:collapse; margin:8px 0 18px; }
        .stats td { text-align:center; padding:8px; }
        .stat-num { font-size:24px; font-weight:bold; color:{{ $accent }}; }
        .stat-lbl { font-size:9px; text-transform:uppercase; letter-spacing:1px; color:#4b5563; }
        .achv-title { font-size:12px; font-weight:bold; color:{{ $accent }}; text-transform:uppercase; letter-spacing:1px; border-bottom:1px solid #e5e7eb; padding-bottom:4px; margin-bottom:8px; }
        .achv { width:100%; border-collapse:collapse; }
        .achv td { width:33%; padding:5px 8px; font-size:10.5px; vertical-align:top; }
        .badge { display:inline-block; padding:2px 6px; border-radius:8px; font-size:8px; font-weight:bold; color:#fff; }
        .signs { width:100%; margin-top:30px; border-collapse:collapse; }
        .signs td { width:50%; text-align:center; padding-top:34px; font-size:11px; }
        .sign-line { width:230px; height:1px; background:#111827; margin:0 auto 5px; }
        .footer { text-align:center; font-size:9px; color:#9ca3af; margin-top:18px; line-height:1.4; }
    </style>
</head>
<body>
<div class="frame">
    <div class="frame-inner">
        @if($logoPath)
            <div style="text-align:center; margin-bottom:6px;"><img src="{{ $logoPath }}" style="height:46px;" alt="{{ $doc->name() }}"></div>
        @endif
        <div class="eyebrow">{{ $doc->name() }} · Hospital Escuela · Programa Residentes Aplicados</div>
        <div class="title">Cuadro de Honor</div>
        <div class="subtitle">Reconocimiento al desempeño académico en interpretación radiológica</div>

        <div class="meta">Se otorga el presente reconocimiento a</div>
        <div class="awardee">{{ $user?->name }}</div>
        <div class="awardee-line"></div>
        <div class="meta">
            {{ $profile->grade }} · {{ $profile->program }}
            @if($profile->rotation) · Rotación {{ $profile->rotation }} @endif
            @if($profile->mentor) · Tutor: {{ $profile->mentor->name }} @endif
        </div>

        <table class="stats">
            <tr>
                <td><div class="stat-num">{{ $stat->level }}</div><div class="stat-lbl">Nivel · {{ $levelTitle }}</div></td>
                <td><div class="stat-num">{{ number_format($stat->xp) }}</div><div class="stat-lbl">Puntos XP</div></td>
                <td><div class="stat-num">{{ $stat->practices_count }}</div><div class="stat-lbl">Prácticas</div></td>
                <td><div class="stat-num">{{ $stat->grade_avg !== null ? number_format($stat->grade_avg, 1) : '—' }}</div><div class="stat-lbl">Promedio</div></td>
                <td><div class="stat-num">{{ $logros->count() }}</div><div class="stat-lbl">Logros</div></td>
            </tr>
        </table>

        @if($logros->count())
        <div class="achv-title">Logros obtenidos</div>
        <table class="achv">
            @foreach($logros->chunk(3) as $row)
            <tr>
                @foreach($row as $ua)
                <td>
                    @php $tierColor = ['bronce'=>'#b45309','plata'=>'#6b7280','oro'=>'#d97706','platino'=>$accent][$ua->achievement->tier] ?? '#6b7280'; @endphp
                    <span class="badge" style="background-color:{{ $tierColor }}">{{ strtoupper($ua->achievement->tier) }}</span>
                    <strong>{{ $ua->achievement->name }}</strong><br>
                    <span style="color:#6b7280">{{ $ua->achievement->description }}</span>
                </td>
                @endforeach
            </tr>
            @endforeach
        </table>
        @endif

        <table class="signs">
            <tr>
                <td><div class="sign-line"></div>Titular del Programa de Residencia</td>
                <td><div class="sign-line"></div>Director del Hospital</td>
            </tr>
        </table>

        <div class="footer">
            Expedido el {{ $today }} · {{ $doc->name() }}@if($doc->legalLine() !== '') · {{ $doc->legalLine() }}@endif · Hospital Escuela.
            @if($doc->contactLine() !== '')<br>{{ $doc->contactLine() }}@endif
            <br>Documento de reconocimiento académico; no sustituye constancias oficiales.
        </div>
    </div>
</div>
</body>
</html>
