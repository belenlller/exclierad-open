@php
    // Tarjeta de cliente frecuente, formato CR-80 (85.6 × 54 mm, el de una tarjeta bancaria).
    // Impresos v2: logotipo y acento de la marca (PrintBrand); nada de nombres escritos a mano. En una
    // tarjeta no caben membrete ni pie: al reverso van el teléfono y la web del centro.
    $doc = $doc ?? \App\Support\Impresos\PrintBrand::for();
    $accent = $doc->accent();
    $logo = $doc->logo(web: true);
    $patientName = trim("{$patient->first_name} {$patient->paternal_last_name} {$patient->maternal_last_name}");
    $contact = implode(' · ', array_filter([$doc->get('contact_phone'), $doc->get('website')]));
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Tarjeta de cliente frecuente · {{ $doc->get('clinic_short') ?: $doc->name() }}</title>
    <style>
        :root { --brand: {{ $accent }}; --ink:#111827; --muted:#6b7280; --line:#e5e7eb; }
        * { box-sizing: border-box; }
        body { margin:0; padding:24px; font-family:'Helvetica Neue',Helvetica,Arial,sans-serif; color:var(--ink); background:#f3f4f6; }
        .toolbar { max-width:85.6mm; margin:0 auto 12px; display:flex; gap:8px; justify-content:flex-end; }
        .toolbar button { padding:6px 12px; border-radius:6px; border:1px solid var(--line); background:#fff; font-size:12px; cursor:pointer; }
        .toolbar button.primary { background:var(--brand); color:#fff; border-color:var(--brand); }
        .card { width:85.6mm; height:53.98mm; margin:0 auto; border-radius:3.18mm; border:1px solid var(--line); background:#fff;
                overflow:hidden; display:flex; flex-direction:column; }
        .band { height:3mm; background:var(--brand); }
        .body { flex:1; padding:3mm 4mm 2.5mm; display:flex; flex-direction:column; }
        .top { display:flex; align-items:center; justify-content:space-between; gap:3mm; }
        .top img { max-height:9mm; max-width:34mm; }
        .clinic { font-size:9pt; font-weight:700; color:var(--brand); }
        .kind { font-size:6.5pt; text-transform:uppercase; letter-spacing:.6px; color:var(--muted); text-align:right; }
        .name { margin-top:3mm; font-size:10pt; font-weight:600; line-height:1.2; }
        .exp { font-size:7.5pt; color:var(--muted); margin-top:.6mm; font-variant-numeric:tabular-nums; }
        .barcode { margin-top:auto; height:10mm; }
        .barcode svg { width:100%; height:100%; display:block; }
        .num { text-align:center; font-family:'Courier New',monospace; font-size:7pt; letter-spacing:1.5px; margin-top:.6mm; }
        .contact { font-size:6pt; color:var(--muted); text-align:center; margin-top:.4mm; }
        @media print {
            body { padding:0; background:#fff; }
            .toolbar { display:none; }
            .card { border:0; border-radius:0; margin:0; }
            @page { size:85.6mm 53.98mm; margin:0; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <button type="button" data-cerrar>Cerrar</button>
        <button type="button" class="primary" data-imprimir>Imprimir tarjeta</button>
    </div>
    <div class="card">
        <div class="band"></div>
        <div class="body">
            <div class="top">
                @if($logo)
                    <img src="{{ $logo }}" alt="{{ $doc->name() }}">
                @else
                    <div class="clinic">{{ $doc->name() }}</div>
                @endif
                <div class="kind">Tarjeta de<br>cliente frecuente</div>
            </div>
            <div class="name">{{ $patientName }}</div>
            <div class="exp">Expediente #{{ $expediente }} · desde {{ $card->issued_on?->format('m/Y') }}</div>
            <div class="barcode">{!! $barcode !!}</div>
            <div class="num">{{ $code }}</div>
            @if($contact !== '')<div class="contact">{{ $contact }}</div>@endif
        </div>
    </div>
    @include('impresos.acciones-web')
</body>
</html>
