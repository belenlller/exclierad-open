{{--
    Pie común de los impresos (va dentro de #pie, fijo en cada hoja): datos sanitarios de la sede
    (licencia o aviso COFEPRIS y responsable sanitario con especialidad y cédulas), aviso de privacidad,
    leyenda legal con el folio y, cuando la sede tiene portal, el QR de acceso.
      $doc        PrintBrand.
      $folioLine  texto final («Folio #123 · Versión 2»).
      $qr         data URI del QR o null.
      $qrText     leyenda del QR (vence el…).
      $qrUrl      URL corta del portal, debajo de la leyenda.
      $extra      list<string> renglones adicionales (p. ej. «Uso exclusivo para…»).
      $clinical   false en impresos que no son documento clínico (nota de venta, corte): sin la leyenda clínica.
    El número de página («Página X de Y») lo estampa App\Support\Impresos\Pdf fuera de este bloque.
--}}
@php
    $folioLine ??= '';
    $qr ??= null;
    $qrText ??= '';
    $qrUrl ??= '';
    $extra ??= [];
    $clinical ??= true;
    $contact = $doc->contactLine();
@endphp
<table width="100%">
    <tr>
        <td style="vertical-align: top; padding-right: 10px;">
            @if ($qr && $qrText !== '')
                <div class="p-qr-text">{{ $qrText }}</div>
                @if ($qrUrl !== '')<div>{{ $qrUrl }}</div>@endif
            @endif
            @if ($contact !== '')<div style="margin-top: 3px;">{{ $contact }}</div>@endif
            @foreach ($doc->sanitaryLines() as $line)
                <div class="p-sanitary">{{ $line }}</div>
            @endforeach
            @if ($doc->privacyLine() !== '')<div>{{ $doc->privacyLine() }}</div>@endif
            @foreach ($extra as $line)
                <div>{{ $line }}</div>
            @endforeach
            <div class="p-legal">{{ trim($doc->legalFooter($clinical).' '.$folioLine) }}</div>
        </td>
        @if ($qr)
            <td style="width: 78px; text-align: right; vertical-align: top;">
                <img src="{{ $qr }}" width="74" height="74" alt="QR de acceso a resultados">
            </td>
        @endif
    </tr>
</table>
