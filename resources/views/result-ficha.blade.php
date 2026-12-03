<!DOCTYPE html>
{{--
    Ficha impresa con QR que recepción entrega al paciente (StudyResultLinkController::ficha). Impresos v2:
    membrete y pie comunes con la marca de la SEDE del estudio. Aquí NO va ninguna credencial ni la fecha
    de nacimiento; el QR abre un enlace de 72 h que pide la fecha de nacimiento al abrirse. Se genera en el
    navegador (no dompdf) y se imprime con Ctrl+P. Solo existe si la sede tiene el módulo de portal.
--}}
@php
    $doc = $doc ?? \App\Support\Impresos\PrintBrand::for($study->branch);
    $accent = $doc->accent();
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>Ficha de acceso a resultados · {{ $doc->name() }}</title>
    @include('impresos.estilos-web', ['doc' => $doc, 'paper' => 'letter'])
    <style>
        body { background: #f3f4f6; }
        .sheet { max-width: 720px; margin: 16px auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 28px 32px; }
        h1 { font-size: 17px; margin: 14px 0 2px; color: #111827; }
        .meta { font-size: 11px; color: #4b5563; }
        .cols { width: 100%; margin-top: 14px; }
        .cols td { vertical-align: top; }
        .qr { width: 232px; }
        .qr svg { width: 220px; height: 220px; display: block; border: 1px solid #e5e7eb; padding: 4px; border-radius: 6px; }
        .data { font-size: 13px; line-height: 1.6; padding-left: 24px; }
        .data .label { display: block; margin-top: 8px; }
        .steps { padding-left: 18px; font-size: 13px; line-height: 1.6; margin: 14px 0 6px; }
        .url { font-family: 'Courier New', monospace; font-size: 10.5px; word-break: break-all; color: #374151; }
        .note { margin-top: 12px; font-size: 11px; color: #4b5563; border-top: 1px solid #e5e7eb; padding-top: 10px; }
        .actions { max-width: 720px; margin: 12px auto 0; text-align: right; }
        @media print { body { background: #fff; } .sheet { border: 0; margin: 0; max-width: none; padding: 0; } .actions { display: none; } }
    </style>
</head>
<body>
    <div class="actions no-print"><button type="button" class="btn-print" data-imprimir>Imprimir ficha</button></div>
    <div class="sheet">
        <div class="membrete">
            @include('impresos.membrete', [
                'doc' => $doc,
                'web' => true,
                'docType' => 'Acceso a resultados',
                'docMeta' => ['Estudio #'.$study->id.' · '.$study->study_date?->format('d/m/Y')],
                'emitidoAt' => $emitidoAt ?? now(),
            ])
        </div>

        <h1>Acceso a su resultado en línea</h1>
        <div class="meta">Portal de resultados · {{ $portalHome }}</div>

        <table class="cols">
            <tr>
                <td class="qr">{!! $qrSvg !!}</td>
                <td class="data">
                    <span class="label" style="margin-top:0">Paciente</span>
                    <strong>{{ $patient?->fullName }}</strong>
                    <span class="label">Estudio</span>
                    {{ $study->studyTypes->pluck('name')->join(', ') }}
                    <span class="label">Unidad</span>
                    {{ $study->branch?->name ?? $doc->name() }}
                    <span class="label">Este código vence</span>
                    <strong>{{ $expiresAt->format('d/m/Y H:i') }}</strong>
                </td>
            </tr>
        </table>

        <ol class="steps">
            <li>Escanee el código QR con la cámara de su celular.</li>
            <li>Le pediremos su <strong>fecha de nacimiento</strong> para confirmar que es usted.</li>
            <li>Verá su interpretación, podrá descargarla en PDF y abrir sus imágenes.</li>
        </ol>

        <span class="label">O escriba esta dirección</span>
        <div class="url">{{ $url }}</div>

        <div class="note">
            Por su seguridad, esta ficha no lleva usuario ni contraseña. Si el código vence, pida uno nuevo
            en {{ $portalHome }} con su correo registrado o en recepción con una identificación oficial. No
            comparta esta ficha.
            @if ($doc->get('contact_phone') !== '') Dudas: {{ $doc->get('contact_phone') }}. @endif
        </div>

        <div class="pie">
            @include('impresos.pie', ['doc' => $doc, 'qr' => null, 'folioLine' => 'Estudio #'.$study->id])
        </div>
    </div>
    @include('impresos.acciones-web')
</body>
</html>
