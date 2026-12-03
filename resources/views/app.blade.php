<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        @php($brand = brand())

        <title inertia>{{ $brand['product'] }}</title>
        <link rel="icon" href="{{ $brand['favicon_url'] }}">
        {{-- Marca para app.js (título de pestaña y barra de progreso) sin esperar a Inertia. --}}
        <meta name="brand-product" content="{{ $brand['product'] }}">
        <meta name="brand-primary" content="{{ $brand['color_primary'] }}">
        <meta name="theme-color" content="{{ $brand['color_nav'] }}">

        {{-- Scripts y estilos (Geist self-hosted vía @fontsource en app.css). Llevan el nonce de la CSP
             (App\Http\Middleware\ContentSecurityPolicy): @vite lo pone solo; a Ziggy se le pasa. --}}
        @routes(null, \Illuminate\Support\Facades\Vite::cspNonce())
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        {{-- Tokens de color de la marca sobre los de app.css (respaldo: los valores del DESIGN-SYSTEM).
             Hex validados en App\Support\Brand; `html:root` gana aunque Vite inyecte CSS después. --}}
        <style>{{ \App\Support\Brand::cssDeclarations() }}</style>
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
        @include('demo.leyenda')
    </body>
</html>
