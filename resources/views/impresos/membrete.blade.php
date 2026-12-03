{{--
    Membrete común de los impresos (va dentro de #membrete, fijo en cada hoja).
      $doc       PrintBrand (sede o instancia): logotipo, nombre, razón social, contacto.
      $docType   título del documento («REPORTE DE INTERPRETACIÓN»).
      $docMeta   list<string> renglones a la derecha (folio, lugar y fecha…); se añade la emisión.
      $emitidoAt fecha y hora de emisión (por omisión, ahora).
      $web       true cuando lo imprime el navegador (logotipo por URL).
    El logotipo mide 56 px de alto (~15 mm impreso) y conserva su área de protección: nada se le pega.
--}}
@php
    $web ??= false;
    $docMeta ??= [];
    $emitidoAt ??= now();
    $logo = $doc->logo($web);
    $contact = $doc->contactLines();
@endphp
<table width="100%">
    <tr>
        <td style="vertical-align: top; width: 58%; padding-right: 12px;">
            @if ($logo)
                <img src="{{ $logo }}" class="m-logo" alt="{{ $doc->name() }}">
            @else
                <div class="m-name">{{ $doc->name() }}</div>
                @if ($doc->get('tagline') !== '')<div class="m-tagline">{{ $doc->get('tagline') }}</div>@endif
            @endif
            @if ($doc->legalLine() !== '')<div class="m-legal">{{ $doc->legalLine() }}</div>@endif
            @if ($doc->branchLabel() !== '')<div class="m-branch">{{ $doc->branchLabel() }}</div>@endif
            @if ($contact !== [])<div class="m-contact">{{ implode(' · ', $contact) }}</div>@endif
        </td>
        <td style="vertical-align: top; text-align: right;">
            <div class="m-doc">{{ mb_strtoupper($docType) }}</div>
            @foreach ($docMeta as $line)
                <div class="m-meta">{!! $line !!}</div>
            @endforeach
            <div class="m-meta">Emitido el {{ $emitidoAt->format('d/m/Y H:i') }}</div>
        </td>
    </tr>
</table>
<div class="m-rule"></div>
