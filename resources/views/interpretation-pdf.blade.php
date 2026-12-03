<!DOCTYPE html>
{{--
    PDF de resultados de interpretación (dompdf, carta vertical). Impresos v2: membrete, pie y estilos
    comunes de resources/views/impresos/. Sin credenciales:
     - Membrete fijo en cada hoja: logotipo de la SEDE del estudio (o de la marca), razón social, contacto;
       título, folio, lugar y fecha, hora de emisión; ficha del paciente (nombre, nacimiento y edad, sexo,
       estudio, médico que envía, fecha del estudio, sede).
     - Pie fijo en cada hoja: QR al portal (result_tokens, enlace personal con caducidad; NUNCA usuario,
       contraseña ni fecha de nacimiento como credencial; solo si la sede tiene el módulo portal),
       domicilio, teléfonos, horario, web, licencia o aviso COFEPRIS, responsable sanitario con especialidad
       y cédulas, aviso de privacidad. «Página X de Y» lo estampa App\Support\Impresos\Pdf.
     - Un apartado por servicio ($reports), cada uno en hoja nueva, con su cuadro de autoría (NOM-004:
       quién realizó, reportó, verificó y aprobó, y cuándo) y su firma: especialidad, cédula profesional
       y de especialidad, solo si existen en el perfil del médico.
     - Variante «carta al médico» ($toDoctor): «Dr(a). … Presente.-» al inicio de cada servicio.
    Todo dato del centro sale de la marca y de la sede (PrintBrand): nada del cliente en el código.
    El cuerpo llega ya saneado (App\Support\ReportHtml). NOM-004: siempre la versión vigente.
    dompdf: layout con tablas (sin flex); lo fijo se repite en cada hoja.
--}}
@php
    $doc = $doc ?? \App\Support\Impresos\PrintBrand::for($study->branch);
    $accent = $doc->accent();
    $patientName = trim("{$patient->paternal_last_name} {$patient->maternal_last_name} {$patient->first_name}");
    $birthDate = $patient->birth_date ? \Carbon\Carbon::parse($patient->birth_date)->format('d/m/Y') : null;
    $sexLabel = match (mb_strtoupper(trim((string) $patient->gender))) {
        'M', 'H', 'MASCULINO', 'HOMBRE' => 'Masculino',
        'F', 'FEMENINO', 'MUJER' => 'Femenino',
        default => 'N/D',
    };
    $doctorName = $doctor?->name;
    $folio = 'Folio #'.$study->id;
    $format ??= \App\Support\Informes\ReportFormat::get();
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Reporte de Interpretación - {{ $doc->name() }}</title>
    @include('impresos.estilos', ['doc' => $doc, 'headH' => 196, 'footH' => 112, 'base' => 11])
    <style>
        .salutation { margin: 0 0 12px; font-size: 11.5px; }
        .report-content { text-align: justify; font-size: {{ $format['body_pt'] }}px; color: #1f2937; }
        /* Reporte con marcado HTML, ya saneado: párrafos, listas y tablas simples. */
        .report-content p { margin: 0 0 6px; }
        .report-content strong { font-weight: bold; }
        .report-content em { font-style: italic; }
        .report-content u { text-decoration: underline; }
        .report-content s { text-decoration: line-through; }
        .report-content ul, .report-content ol { margin: 0 0 6px; padding-left: 20px; }
        .report-content h1, .report-content h2, .report-content h3,
        .report-content h4, .report-content h5, .report-content h6 { font-size: 12px; margin: 8px 0 4px; color: #111827; }
        .report-content table { border-collapse: collapse; margin: 4px 0 8px; }
        .report-content td, .report-content th { border: 1px solid #e5e7eb; padding: 3px 6px; vertical-align: top; }
        .report-content blockquote { margin: 0 0 6px 16px; }
        /* Matriz 2, renglón 60: imágenes clave insertadas en el editor. */
        .report-content img { max-width: 100%; max-height: 300px; margin: 4px 0; }
        .authors { width: 100%; margin-top: 14px; font-size: 8.5px; }
        .authors td { padding: 4px 8px; border: 1px solid #e5e7eb; width: 50%; }

        .signature-section { margin-top: 30px; text-align: center; page-break-inside: avoid; }
        .signature-line { width: 260px; border-bottom: 1px solid #374151; margin: 0 auto 8px; }
        .doctor-name { font-weight: bold; color: #111827; margin: 0; font-size: 12px; }
        .doctor-title { font-size: 9.5px; color: #4b5563; margin: 1px 0 0; }
    </style>
</head>
<body>

    <!-- Membrete de la sede + ficha del paciente (fijo en cada hoja) -->
    <div id="membrete">
        @include('impresos.membrete', [
            'doc' => $doc,
            'docType' => $format['title'],
            'docMeta' => [$doc->placeAndDate($issuedAt), $folio],
            'emitidoAt' => $emitidoAt ?? now(),
        ])
        <table class="ficha">
            <tr>
                <td class="k">Paciente</td>
                <td width="38%"><strong>{{ $patientName }}</strong></td>
                <td class="k">Nacimiento / edad</td>
                <td width="30%">{{ $birthDate ?? 'N/D' }}{{ $patient->age !== null ? ' · '.$patient->age.' años' : '' }}</td>
            </tr>
            <tr>
                <td class="k">Estudio</td>
                <td>{{ $servicesLabel !== '' ? $servicesLabel : 'Estudio clínico' }}</td>
                <td class="k">Sexo</td>
                <td>{{ $sexLabel }}</td>
            </tr>
            <tr>
                <td class="k">Médico que envía</td>
                <td>{{ $doctorName ?? 'A quien corresponda' }}</td>
                <td class="k">Fecha del estudio</td>
                <td>{{ \Carbon\Carbon::parse($study->study_date)->format('d/m/Y H:i') }}@if ($study->branch) · {{ $study->branch->displayShortName() }}@endif</td>
            </tr>
        </table>
    </div>

    <!-- Pie: QR al portal + datos sanitarios de la sede + aviso de privacidad (fijo en cada hoja) -->
    <div id="pie">
        @include('impresos.pie', [
            'doc' => $doc,
            'qr' => $qrDataUri,
            'qrText' => $tokenExpiresAt ? 'Escanee el código para ver su estudio e interpretación. Enlace personal: le pedirá su fecha de nacimiento y vence el '.$tokenExpiresAt->format('d/m/Y H:i').'.' : '',
            'qrUrl' => $tokenExpiresAt ? \App\Support\PortalUrl::route('results.portal') : '',
            'folioLine' => $folio.(count($reports) === 1 ? ' · Versión '.$reports[0]['interpretation']->version.' del reporte' : ''),
        ])
    </div>

    @foreach ($reports as $report)
    @php
        $interpretation = $report['interpretation'];
        $radiologist = $report['radiologist'];
        $signaturePath = $report['signaturePath'];
        $sealHash = $report['sealHash'];
        $isApproved = (int) $interpretation->status === 11;
        $statusLabel = match ((int) $interpretation->status) { 11 => 'Aprobado', 9 => 'En revisión', default => 'Borrador' };
    @endphp
    <div @if (! $loop->first) style="page-break-before: always;" @endif>

    @if ($toDoctor)
        <!-- Carta al médico: dirigida a quien envía -->
        <div class="salutation">
            <strong>{{ $doctorName ? \App\Support\DoctorTitle::address($doctorName) : 'A quien corresponda' }}</strong><br>
            <strong>Presente.-</strong>
        </div>
    @endif

    <!-- Texto del reporte (versión VIGENTE — inmutable, NOM-004). -->
    <h2 class="doc-title">{{ $interpretation->studyType->name }}</h2>
    <div class="doc-underline"></div>
    @if (! empty($report['combinedWith']))
        <p style="margin: 0 0 8px; font-size: 9px; color: #475569;">Informe combinado con: {{ implode('; ', $report['combinedWith']) }}</p>
    @endif
    @unless ($isApproved)
        <div class="banner">BORRADOR: sin validez como resultado hasta su aprobación</div>
    @endunless

    @if (!empty($interpretation->tecnica))
        <div style="margin-bottom:10px;">
            <span class="label">{{ $format['label_tecnica'] }}</span>
            <div class="report-content">{!! nl2br(e($interpretation->tecnica)) !!}</div>
        </div>
    @endif

    <div style="margin-bottom:10px;">
        {{-- Un reporte en HTML trae sus propias secciones (técnica, hallazgos, conclusión). --}}
        @unless ($report['isHtml'] && empty($interpretation->tecnica) && empty($interpretation->impresion))
            <span class="label">{{ $format['label_hallazgos'] }}</span>
        @endunless
        <div class="report-content">{!! $report['body'] !!}</div>
    </div>

    @if (!empty($interpretation->impresion))
        <div style="margin-bottom:10px;">
            <span class="label">{{ $format['label_impresion'] }}</span>
            <div class="report-content">{!! nl2br(e($interpretation->impresion)) !!}</div>
        </div>
    @endif

    @php $dxList = is_array($interpretation->diagnoses) ? $interpretation->diagnoses : []; @endphp
    @if (count($dxList))
        <div style="margin-bottom:10px;">
            <span class="label">Diagnósticos y clasificación</span>
            <div class="report-content" style="font-size:10.5px;">
                @foreach ($dxList as $dx)
                    <div>
                        {{-- Cédula 125: BI-RADS y ACR llevan su sistema delante del código. --}}
                        <strong>{{ in_array($dx['type'] ?? '', ['BIRADS', 'ACR'], true) ? ($dx['type'] === 'BIRADS' ? 'BI-RADS ' : 'ACR ') : '' }}{{ $dx['code'] ?? '' }}</strong>: {{ $dx['description'] ?? '' }}
                        @if (!empty($dx['is_primary'])) <em>(principal)</em> @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    @if (! empty($linkedDocuments))
        <div style="margin-bottom:10px;">
            <span class="label">Documentos asociados al informe</span>
            <div class="report-content" style="font-size:10px;">
                @foreach ($linkedDocuments as $line)<div>{{ $line }}</div>@endforeach
            </div>
        </div>
    @endif

    <!-- Autoría (NOM-004): quién realizó el estudio, quién reportó, verificó y aprobó, y cuándo. -->
    @php $sig = $report['signatures'] ?? ['required' => 1]; @endphp
    @if ($format['show_authorship'])
    <table class="authors">
        <tr>
            <td><span class="label">Reportado por</span><br>{{ $interpretation->user?->name ?? '—' }}</td>
            <td><span class="label">Fecha del reporte</span><br>{{ optional($interpretation->created_at)->format('d/m/Y H:i') ?? '—' }}</td>
        </tr>
        <tr>
            <td><span class="label">Verificado por</span><br>{{ $interpretation->reviewer?->name ?? '—' }}</td>
            <td><span class="label">Estatus del reporte</span><br>{{ $statusLabel }}</td>
        </tr>
        {{-- Cédula 119 y 126: si lo transcribió alguien sin perfil de firma, consta junto a quien validó y firmó. --}}
        @if ($interpretation->practiceSource)
        <tr>
            <td><span class="label">Transcribió (sin perfil de firma)</span><br>{{ $interpretation->practiceSource->user?->name }}</td>
            <td><span class="label">Firma de transcripción</span><br>{{ optional($interpretation->practiceSource->transcription_signed_at)->format('d/m/Y H:i') ?? 'Sin firmar' }}</td>
        </tr>
        @endif
        {{-- Matriz 2, renglón 60: firmas de elaboración y revisión del servicio. --}}
        @if ($sig['required'] >= 2 && ! empty($sig['elaboracion']) && ! $interpretation->practiceSource)
        <tr>
            <td><span class="label">Elaboró (firma)</span><br>{{ $sig['elaboracion']['user'] }}</td>
            <td><span class="label">Fecha de la firma</span><br>{{ \Carbon\Carbon::parse($sig['elaboracion']['at'])->format('d/m/Y H:i') }}</td>
        </tr>
        @endif
        @if ($sig['required'] >= 3 && ! empty($sig['revision']))
        <tr>
            <td><span class="label">Revisó (firma)</span><br>{{ $sig['revision']['user'] }}</td>
            <td><span class="label">Fecha de la firma</span><br>{{ \Carbon\Carbon::parse($sig['revision']['at'])->format('d/m/Y H:i') }}</td>
        </tr>
        @endif
        <tr>
            <td><span class="label">Aprobado por</span><br>{{ $interpretation->approver?->name ?? '—' }}</td>
            <td><span class="label">Fecha de aprobación</span><br>{{ optional($interpretation->approved_at)->format('d/m/Y H:i') ?? '—' }}</td>
        </tr>
        <tr>
            <td><span class="label">Realizó el estudio</span><br>{{ $technician?->name ?? '—' }}</td>
            <td><span class="label">Equipo</span><br>{{ $study->equipment?->name ?? '—' }}</td>
        </tr>
    </table>
    @endif

    <!-- Firma del médico que interpreta: especialidad y cédulas solo si existen en su perfil -->
    <div class="signature-section">
        {{-- La firma se estampa solo en un informe aprobado: un borrador no lleva firma. --}}
        @if ($signaturePath && $isApproved)
            <img src="{{ $signaturePath }}" style="height: 80px; margin-bottom: 4px;" alt="Firma del médico">
        @else
            <div style="height: 46px;"></div>
        @endif
        <div class="signature-line"></div>
        <p class="doctor-name">{{ $radiologist?->name ?? 'Médico interpretante' }}</p>
        @if ($radiologist?->specialty)
            <p class="doctor-title">{{ $radiologist->specialty }}</p>
        @endif
        @if ($radiologist?->professional_id)
            <p class="doctor-title">Cédula profesional: {{ $radiologist->professional_id }}</p>
        @endif
        @if ($radiologist?->specialty_professional_id)
            <p class="doctor-title">Cédula de especialidad: {{ $radiologist->specialty_professional_id }}</p>
        @endif
        @if (!empty($sealHash))
            <p class="doctor-title" style="font-size:7px; color:#6b7280;">Folio de integridad: {{ strtoupper(substr($sealHash, 0, 16)) }}</p>
        @endif
        {{-- «Aprobado el» solo si el informe está aprobado: un borrador nunca dice lo contrario que su franja. --}}
        @if ($isApproved && $interpretation->approved_at)
            <p class="doctor-title">Aprobado el {{ $interpretation->approved_at->format('d/m/Y H:i') }}</p>
        @endif
        @if (count($reports) > 1)
            <p class="doctor-title" style="font-size:7.5px; color:#6b7280;">Versión {{ $interpretation->version }} del reporte</p>
        @endif
    </div>
    @if ($format['closing_note'] !== '')
        <p style="margin-top: 14px; font-size: 8.5px; font-style: italic; color: #64748b;">{{ $format['closing_note'] }}</p>
    @endif
    </div>
    @endforeach

</body>
</html>
