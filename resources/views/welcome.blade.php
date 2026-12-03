<!DOCTYPE html>
{{-- Página de bienvenida de respaldo (sin ruta propia: el sistema aterriza en el login).
     Solo marca de la instalación (config/brand.php); sin imágenes de terceros. --}}
@php($b = brand())
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ $b['product'] }} · {{ $b['clinic_name'] }}</title>
        <link rel="icon" href="{{ $b['favicon_url'] }}">
        <style>
            body { margin:0; min-height:100vh; display:flex; align-items:center; justify-content:center;
                   background:#f8fafc; color:#0f172a; font-family:ui-sans-serif,system-ui,sans-serif; }
            .card { max-width:420px; padding:32px; background:#fff; border:1px solid #e2e8f0; border-radius:12px; text-align:center; }
            .mark { width:56px; height:56px; margin:0 auto 16px; border-radius:12px; display:flex; align-items:center;
                    justify-content:center; font-size:28px; font-weight:700;
                    background:{{ $b['color_primary'] }}; color:{{ $b['primary_foreground'] }}; }
            h1 { margin:0; font-size:20px; }
            p { margin:6px 0 0; color:#475569; font-size:14px; }
            a { display:inline-block; margin-top:20px; padding:9px 18px; border-radius:6px; text-decoration:none;
                background:{{ $b['color_primary'] }}; color:{{ $b['primary_foreground'] }}; font-weight:600; font-size:14px; }
        </style>
    </head>
    <body>
        <div class="card">
            @if($b['logo_url'])
                <img src="{{ $b['logo_url'] }}" alt="{{ $b['clinic_name'] }}" style="height:56px; margin-bottom:16px;">
            @else
                <div class="mark">{{ mb_strtoupper(mb_substr($b['product'], 0, 1)) }}</div>
            @endif
            <h1>{{ $b['clinic_name'] }}</h1>
            <p>{{ $b['product'] }}@if($b['vendor']) · {{ $b['tagline'] }}@endif</p>
            <a href="{{ url('/') }}">Iniciar sesión</a>
        </div>
    </body>
</html>
