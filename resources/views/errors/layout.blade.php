@php
    // Páginas de error con la marca (hallazgo m-2 del beta). Sin datos internos: nunca el mensaje de la
    // excepción, la ruta ni el framework. Autocontenidas (sin Vite): salen aunque falle el build o la base.
    $brand = brand();
    $colors = \App\Support\Brand::cssVariables();
    $portal = \App\Support\PortalUrl::isPortalHost(request()->getHost());
    $home = $portal ? url('/resultados') : url('/');
    $homeLabel = $portal ? 'Ir al portal de resultados' : 'Ir al inicio';
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title') · {{ $brand['clinic_name'] }}</title>
    <link rel="icon" href="{{ $brand['favicon_url'] }}">
    <style>
        :root { --primary: {{ $colors['--primary-token'] }}; --primary-hover: {{ $colors['--primary-hover'] }}; --on-primary: {{ $colors['--primary-foreground'] }}; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px 16px;
               background: #f8fafc; color: #0f172a; font: 15px/1.55 ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; }
        main { width: 100%; max-width: 440px; }
        .marca { margin-bottom: 24px; }
        .marca img { display: block; height: 48px; max-width: 220px; object-fit: contain; }
        .marca p { margin: 0; font-size: 18px; font-weight: 600; }
        .tarjeta { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 28px 24px; box-shadow: 0 1px 2px rgba(15, 23, 42, .05); }
        .codigo { margin: 0 0 6px; font-size: 12px; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: #64748b; }
        h1 { margin: 0 0 10px; font-size: 22px; line-height: 1.25; font-weight: 600; letter-spacing: -.01em; }
        .mensaje { margin: 0 0 22px; color: #475569; }
        .boton { display: inline-flex; align-items: center; justify-content: center; min-height: 40px; padding: 0 18px; border-radius: 8px;
                 background: var(--primary); color: var(--on-primary); font-weight: 600; text-decoration: none; }
        .boton:hover { background: var(--primary-hover); }
        .boton:focus-visible { outline: 2px solid var(--primary); outline-offset: 3px; }
        .ayuda { margin: 18px 0 0; font-size: 13px; color: #64748b; }
        .ayuda a { color: inherit; }
        footer { margin-top: 20px; font-size: 12px; color: #94a3b8; text-align: center; }
    </style>
</head>
<body>
    <main>
        <div class="marca">
            @if ($brand['logo_url'])
                <img src="{{ $brand['logo_url'] }}" alt="{{ $brand['clinic_name'] }}">
            @else
                <p>{{ $brand['clinic_name'] }}</p>
            @endif
        </div>
        <div class="tarjeta">
            <p class="codigo">Error @yield('code')</p>
            <h1>@yield('title')</h1>
            <p class="mensaje">@yield('message')</p>
            <a class="boton" href="{{ $home }}">{{ $homeLabel }}</a>
            @if ($brand['contact_phone'])
                <p class="ayuda">¿Necesita ayuda? Llame a recepción: {{ $brand['contact_phone'] }}.</p>
            @endif
        </div>
        <footer>© {{ date('Y') }} {{ $brand['clinic_name'] }}</footer>
    </main>
</body>
</html>
