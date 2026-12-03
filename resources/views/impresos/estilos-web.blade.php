{{--
    Estilos comunes de los impresos que se imprimen desde el NAVEGADOR (nota de venta, hoja del corte,
    ficha del portal): las mismas clases que impresos/estilos.blade.php (dompdf), pero el membrete y el
    pie van en el flujo de la hoja y la impresión se ajusta con @media print.
      $doc       PrintBrand.
      $paper     tamaño de @page («letter», «letter landscape»…).
--}}
@php
    $accent = $doc->accent();
    $paper ??= 'letter';
@endphp
<style>
    * { box-sizing: border-box; }
    body { font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; color: #111827; margin: 0; padding: 20px 28px; font-size: 10.5px; line-height: 1.4; background: #fff; }
    table { border-collapse: collapse; }
    .num { font-variant-numeric: tabular-nums; text-align: right; white-space: nowrap; }
    .mono { font-family: 'Courier New', Courier, monospace; }
    .muted { color: #6b7280; }
    .small { font-size: 8.5px; }

    /* Membrete */
    .membrete { margin-bottom: 8px; }
    .m-logo { height: 52px; }
    .m-name { font-size: 16px; font-weight: 800; color: {{ $accent }}; letter-spacing: .3px; }
    .m-tagline { font-size: 8.5px; color: #6b7280; text-transform: uppercase; letter-spacing: 1px; margin-top: 1px; }
    .m-legal { font-size: 8.5px; color: #4b5563; margin-top: 3px; }
    .m-branch { font-size: 8.5px; color: #111827; font-weight: 700; margin-top: 2px; }
    .m-contact { font-size: 7.5px; color: #6b7280; margin-top: 2px; line-height: 1.35; }
    .m-doc { font-size: 13px; font-weight: 800; color: #111827; text-transform: uppercase; letter-spacing: .6px; }
    .m-meta { font-size: 8.5px; color: #4b5563; margin-top: 2px; }
    .m-meta b { color: #111827; }
    .m-rule { border-top: 2px solid {{ $accent }}; margin: 6px 0; }

    /* Rejillas */
    .ficha { width: 100%; }
    .ficha td { padding: 3px 6px; border: 1px solid #e5e7eb; background: #f9fafb; font-size: 9px; vertical-align: top; }
    .ficha .k { color: #6b7280; font-weight: 700; font-size: 7.5px; text-transform: uppercase; letter-spacing: .4px; width: 15%; }
    .grid { width: 100%; margin-bottom: 8px; }
    .grid td, .grid th { padding: 3px 6px; border: 1px solid #e5e7eb; vertical-align: top; text-align: left; }
    .grid th { background: #f3f4f6; font-size: 7.5px; text-transform: uppercase; color: #4b5563; letter-spacing: .3px; font-weight: 700; }
    .grid th.num, .grid td.num { text-align: right; }
    .grid tr.total td { background: #f9fafb; font-weight: 800; border-top: 2px solid {{ $accent }}; }
    .label { font-weight: 700; color: #6b7280; font-size: 7.5px; text-transform: uppercase; letter-spacing: .4px; }
    .section { font-size: 9.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .4px; color: {{ $accent }}; margin: 10px 0 4px; border-bottom: 1px solid #e5e7eb; padding-bottom: 2px; }
    .banner { text-align: center; font-size: 9px; font-weight: 700; color: #b45309; border: 1px solid #f5d0a9; background: #fff7ed; padding: 4px 8px; margin: 0 0 8px; border-radius: 4px; }
    .banner.danger { color: #9f1239; border-color: #fda4af; background: #fff1f2; }
    .banner.info { color: #1e3a8a; border-color: #bfdbfe; background: #eff6ff; }

    /* Pie */
    .pie { margin-top: 10px; border-top: 1px solid #d1d5db; padding-top: 5px; font-size: 7.5px; line-height: 1.4; color: #4b5563; }
    .p-sanitary { font-weight: 700; color: #111827; font-size: 7.8px; }
    .p-qr-text { font-weight: 700; color: #111827; font-size: 7.8px; }
    .p-legal { color: #6b7280; margin-top: 3px; }

    /* Firmas */
    .signatures { width: 100%; margin-top: 26px; page-break-inside: avoid; }
    .signatures td { width: 50%; text-align: center; vertical-align: top; padding: 0 8px; }
    .sign-space { height: 40px; }
    .sign-line { width: 230px; border-top: 1px solid #374151; margin: 4px auto 4px; }
    .sign-name { font-weight: 700; font-size: 10.5px; margin: 0; color: #111827; }
    .sign-meta { font-size: 8.5px; color: #4b5563; margin: 1px 0 0; }

    /* Botonera que no se imprime */
    .toolbar { text-align: right; margin-bottom: 10px; }
    .btn-print { padding: 7px 16px; background: {{ $accent }}; color: #fff; border: none; border-radius: 6px; cursor: pointer; font-weight: 600; font-size: 12px; }
    @media print { body { padding: 0; } .no-print { display: none; } @page { size:{{ $paper }}; margin: 9mm; } }
</style>
