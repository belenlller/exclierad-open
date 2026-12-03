<!DOCTYPE html>
{{--
    Consentimiento informado del protocolo de un estudio (cédula 98 y 108; NOM-004-SSA3 §10): datos del
    paciente y del estudio, el texto del protocolo, la preparación y los espacios de firma del paciente o su
    representante, del testigo y de quien informa.
--}}
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ $title }} {{ $study->id }}</title>
    @include('impresos.estilos', ['doc' => $doc, 'headH' => 150, 'footH' => 80])
    <style>
        .box { border: 1px solid #e5e7eb; border-radius: 6px; padding: 8px 10px; margin: 8px 0; }
        .k { color: #6b7280; font-size: 8px; text-transform: uppercase; letter-spacing: .4px; }
        .firmas { width: 100%; margin-top: 46px; }
        .firmas td { width: 33%; text-align: center; padding: 0 10px; vertical-align: top; }
        .linea { border-top: 1px solid #111827; padding-top: 4px; font-size: 9px; }
        .texto { white-space: pre-line; text-align: justify; line-height: 1.5; }
    </style>
</head>
<body>
    <div id="membrete">
        @include('impresos.membrete', [
            'doc' => $doc,
            'docType' => 'Consentimiento informado',
            'docMeta' => [$doc->placeAndDate(now()), 'Estudio #'.$study->id, 'Expediente '.$patient->id],
        ])
    </div>
    <div id="pie">
        @include('impresos.pie', [
            'doc' => $doc,
            'folioLine' => 'Estudio #'.$study->id.' · Expediente '.$patient->id,
        ])
    </div>

    <h1 class="doc-title">{{ $title }}</h1>
    <div class="doc-underline"></div>

    <div class="box">
        <table width="100%">
            <tr><td class="k" width="22%">Paciente</td><td><strong>{{ mb_strtoupper($patient->full_name) }}</strong></td></tr>
            <tr><td class="k">Edad y sexo</td><td>{{ $patient->age }} años · {{ $patient->gender }}</td></tr>
            <tr><td class="k">Estudio</td><td>{{ $services }}</td></tr>
            @if ($study->doctor)<tr><td class="k">Médico que envía</td><td>{{ $study->doctor->name }}</td></tr>@endif
        </table>
    </div>

    <div class="texto">{{ $protocol->consent_text ?: 'Declaro que se me explicó en qué consiste el estudio, sus beneficios, riesgos y alternativas, que pude hacer preguntas y que autorizo su realización.' }}</div>

    @if ($protocol->requires_contrast)
        <p class="texto"><strong>Medio de contraste.</strong> Se me informó que el estudio requiere la aplicación de medio de contraste y declaré mis alergias y antecedentes.</p>
    @endif
    @if ($protocol->preparation)
        <p class="texto"><strong>Preparación.</strong> {{ $protocol->preparation }}</p>
    @endif

    <table class="firmas">
        <tr>
            <td><div class="linea">Paciente o representante legal</div></td>
            <td><div class="linea">Testigo</div></td>
            <td><div class="linea">Personal que informa</div></td>
        </tr>
    </table>
</body>
</html>
