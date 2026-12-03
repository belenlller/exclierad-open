{{--
    Estilos comunes de los impresos (sistema v2). Sirven para dompdf (PDF) y para el navegador (HTML
    que se imprime con Ctrl+P): solo tablas y colores sólidos, sin flex ni degradados.

    Recibe:
      $doc     PrintBrand de la sede o la instancia (el acento sale de la marca, nunca escrito aquí).
      $headH   alto del membrete en px (por omisión 150; con ficha del paciente, 190).
      $footH   alto del pie en px (por omisión 104).
      $side    margen lateral en px (48 = 36 pt, el mismo que usa Impresos\Pdf para el número de página).
      $base    tamaño base de la letra en px (10.5).
    Tipografía: Helvetica, la fuente base de dompdf (no se embebe y se imprime nítida).
--}}
@php
    $accent = $doc->accent();
    $headH ??= 150;
    $footH ??= 104;
    $side ??= 48;
    $base ??= 10.5;
@endphp
<style>
    @page { margin: {{ $headH + 28 }}px {{ $side }}px {{ $footH + 30 }}px {{ $side }}px; }
    body { font-family: 'Helvetica', Arial, sans-serif; color: #111827; font-size: {{ $base }}px; line-height: 1.45; margin: 0; }
    table { border-collapse: collapse; }

    /* Membrete y pie fijos: dompdf los repite en cada hoja */
    #membrete { position:fixed; top: -{{ $headH + 14 }}px; left: 0; right: 0; height: {{ $headH }}px; }
    #pie { position:fixed; bottom: -{{ $footH + 16 }}px; left: 0; right: 0; height: {{ $footH }}px; border-top: 1px solid #d1d5db; padding-top: 6px; font-size: 7.5px; line-height: 1.4; color: #4b5563; }

    .m-logo { height: 56px; }
    .m-name { font-size: 16px; font-weight: bold; color: {{ $accent }}; letter-spacing: .3px; }
    .m-tagline { font-size: 8.5px; color: #6b7280; text-transform: uppercase; letter-spacing: 1px; margin-top: 1px; }
    .m-legal { font-size: 8.5px; color: #4b5563; margin-top: 3px; }
    .m-branch { font-size: 8.5px; color: #111827; font-weight: bold; margin-top: 2px; }
    .m-contact { font-size: 7.5px; color: #6b7280; margin-top: 2px; line-height: 1.35; }
    .m-doc { font-size: 13px; font-weight: bold; color: #111827; text-transform: uppercase; letter-spacing: .6px; }
    .m-meta { font-size: 8.5px; color: #4b5563; margin-top: 2px; }
    .m-meta b { color: #111827; }
    .m-rule { border-top: 2px solid {{ $accent }}; margin: 6px 0 6px; }

    /* Ficha del paciente (membrete) y rejillas de datos */
    .ficha { width: 100%; }
    .ficha td { padding: 3px 6px; border: 1px solid #e5e7eb; background-color: #f9fafb; font-size: 9px; vertical-align: top; }
    .ficha .k { color: #6b7280; font-weight: bold; font-size: 7.5px; text-transform: uppercase; letter-spacing: .4px; width: 15%; }
    .grid { width: 100%; margin-bottom: 8px; }
    .grid td, .grid th { padding: 3px 6px; border: 1px solid #e5e7eb; vertical-align: top; text-align: left; }
    .grid th { background-color: #f3f4f6; font-size: 7.5px; text-transform: uppercase; color: #4b5563; letter-spacing: .3px; font-weight: bold; }
    .grid tr.total td, .grid tr.subtotal td { background-color: #f9fafb; font-weight: bold; border-top: 2px solid {{ $accent }}; }
    .num { text-align: right; white-space: nowrap; }
    .mono { font-family: 'Courier', monospace; }
    .label { font-weight: bold; color: #6b7280; font-size: 7.5px; text-transform: uppercase; letter-spacing: .4px; }
    .muted { color: #6b7280; }
    .small { font-size: 8.5px; }

    .doc-title { font-size: 13.5px; font-weight: bold; text-transform: uppercase; text-align: center; margin: 0 0 2px; color: #111827; }
    .doc-subtitle { text-align: center; font-size: 9px; color: #4b5563; margin: 0 0 4px; }
    .doc-underline { width: 64px; height: 3px; background-color: {{ $accent }}; margin: 0 auto 12px; }
    .section { font-size: 9.5px; font-weight: bold; text-transform: uppercase; letter-spacing: .4px; color: {{ $accent }}; margin: 12px 0 4px; border-bottom: 1px solid #e5e7eb; padding-bottom: 2px; }
    .banner { text-align: center; font-size: 9px; font-weight: bold; color: #b45309; border: 1px solid #f5d0a9; background-color: #fff7ed; padding: 4px 8px; margin: 0 0 10px; }
    .banner.danger { color: #9f1239; border-color: #fda4af; background-color: #fff1f2; }
    .banner.info { color: #1e3a8a; border-color: #bfdbfe; background-color: #eff6ff; }

    /* Pie */
    .p-sanitary { font-weight: bold; color: #111827; font-size: 7.8px; }
    .p-qr-text { font-weight: bold; color: #111827; font-size: 7.8px; }
    .p-legal { color: #6b7280; margin-top: 3px; }

    /* Firmas */
    .signatures { width: 100%; margin-top: 26px; page-break-inside: avoid; }
    .signatures td { width: 50%; text-align: center; vertical-align: top; padding: 0 8px; }
    .sign-space { height: 56px; }
    .sign-line { width: 230px; border-top: 1px solid #374151; margin: 4px auto 4px; }
    .sign-name { font-weight: bold; font-size: 10.5px; margin: 0; color: #111827; }
    .sign-meta { font-size: 8.5px; color: #4b5563; margin: 1px 0 0; }
    .seal { display: inline-block; margin-top: 6px; padding: 4px 8px; border: 1.5px solid {{ $accent }}; color: {{ $accent }}; font-size: 7.5px; text-align: left; line-height: 1.35; }
</style>
