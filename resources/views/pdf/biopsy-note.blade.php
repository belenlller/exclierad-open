<!DOCTYPE html>
{{--
    Nota del procedimiento de biopsia (NOM-004), dompdf carta vertical. Impresos v2: membrete, pie y
    estilos comunes de resources/views/impresos/, con la marca de la SEDE del estudio. Se imprime la
    versión VIGENTE; si aún es borrador lo dice el documento. Folio de integridad del sello SHA-256.
    Con resultado y correlación firmada (BiopsyResultPdfService) es además el RESULTADO DE BIOPSIA que
    se entrega al paciente por correo, WhatsApp y portal: $docType = 'Resultado de biopsia', y entonces
    lleva el QR al portal cuando la sede tiene ese módulo ($qrDataUri / $tokenExpiresAt).
--}}
@use('App\Models\BiopsyProcedure')
@use('App\Models\BiopsySpecimen')
@use('App\Models\PathologyResult')
@use('App\Models\RadpathCorrelation')
@php
    $docType ??= 'Nota del procedimiento';
    $result ??= null;
    $correlation ??= null;
    $correlationSealHash ??= null;
    $qrDataUri ??= null;
    $tokenExpiresAt ??= null;
    $doc = $doc ?? \App\Support\Impresos\PrintBrand::for($study->branch);
    $schema = \App\Http\Controllers\ProcedureClinicalController::NOTE_SCHEMAS[BiopsyProcedure::NOTE_TYPE];
    $s = $note->structured ?? [];
    $signer = $note->approver ?? $note->author;
    $performedAt = $procedure->performed_at ?? $study->study_date;
    $folio = $procedure->folio.' · v'.$note->version;
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ $docType }} {{ $procedure->folio }}</title>
    @include('impresos.estilos', ['doc' => $doc, 'headH' => 150, 'footH' => 104])
</head>
<body>
    <div id="membrete">
        @include('impresos.membrete', [
            'doc' => $doc,
            'docType' => $docType,
            'docMeta' => [$doc->placeAndDate($performedAt), 'Folio '.$folio, 'Estudio #'.$study->id],
            'emitidoAt' => $emitidoAt ?? now(),
        ])
    </div>
    <div id="pie">
        @include('impresos.pie', [
            'doc' => $doc,
            'qr' => $qrDataUri,
            'qrText' => $tokenExpiresAt ? 'Escanee el código para ver su resultado. Enlace personal: le pedirá su fecha de nacimiento y vence el '.$tokenExpiresAt->format('d/m/Y H:i').'.' : '',
            'qrUrl' => $tokenExpiresAt ? \App\Support\PortalUrl::route('results.portal') : '',
            'folioLine' => 'Folio '.$folio.($sealHash ? ' · folio de integridad '.strtoupper(substr($sealHash, 0, 16)) : '').' · Estudio #'.$study->id,
        ])
    </div>

    <h1 class="doc-title">{{ $docType }}</h1>
    <p class="doc-subtitle">{{ $study->studyTypes->firstWhere('is_interventional', true)?->name ?? $study->studyTypes->first()?->name }}</p>
    <div class="doc-underline"></div>

    @unless ($note->finalized_at)
        <div class="banner">BORRADOR: SIN VALIDEZ CLÍNICA HASTA SU FINALIZACIÓN</div>
    @endunless

    <table class="grid">
        <tr>
            <td width="18%"><span class="label">Paciente</span></td>
            <td width="42%"><strong>{{ $patient->full_name }}</strong></td>
            <td width="18%"><span class="label">Nacimiento / edad</span></td>
            <td width="22%">{{ $patient->birth_date?->format('d/m/Y') ?? 'N/D' }} · {{ $patient->age !== null ? $patient->age.' años' : 'N/D' }}</td>
        </tr>
        <tr>
            <td><span class="label">Procedimiento</span></td>
            <td>{{ $study->studyTypes->firstWhere('is_interventional', true)?->name ?? $study->studyTypes->first()?->name }} · {{ $performedAt?->format('d/m/Y H:i') }}</td>
            <td><span class="label">Médico que envía</span></td>
            <td>{{ $study->doctor?->name ?? 'A quien corresponda' }}</td>
        </tr>
        <tr>
            <td><span class="label">Lesión objetivo</span></td>
            <td>{{ BiopsyProcedure::ORGANS[$procedure->target_organ] ?? '' }}, {{ $procedure->target_site }}</td>
            <td><span class="label">Lateralidad</span></td>
            <td><strong>{{ BiopsyProcedure::LATERALITIES[$procedure->laterality] ?? 'N/D' }}</strong></td>
        </tr>
        <tr>
            <td><span class="label">Indicación</span></td>
            <td>{{ $procedure->indication }}</td>
            <td><span class="label">Clasificación previa</span></td>
            <td>{{ $procedure->prior_classification_system ? $procedure->prior_classification_system.' '.$procedure->prior_classification : 'No aplica' }}</td>
        </tr>
        <tr>
            <td><span class="label">Anticoagulación</span></td>
            <td>{{ BiopsyProcedure::ANTICOAGULANT_STATUS[$procedure->anticoagulant_status] ?? 'N/D' }}{{ $procedure->anticoagulant_detail ? ': '.$procedure->anticoagulant_detail : '' }}</td>
            <td><span class="label">Alergias</span></td>
            <td>{{ $procedure->allergies ?: 'Negadas' }}</td>
        </tr>
        <tr>
            <td><span class="label">Consentimiento</span></td>
            <td colspan="3">{{ $consent ? 'Firmado el '.$consent->signed_at->format('d/m/Y H:i').($consent->witness ? ' (testigo: '.$consent->witness.')' : '') : 'Sin consentimiento firmado' }}</td>
        </tr>
    </table>

    <div class="section">Descripción del procedimiento</div>
    <table class="grid">
        @foreach ($schema as $field)
            @php
                $val = $s[$field['key']] ?? null;
                if ($field['type'] === 'select' && $val) { $val = $field['options'][$val] ?? $val; }
            @endphp
            <tr>
                <td width="26%"><span class="label">{{ $field['label'] }}</span></td>
                <td>{!! nl2br(e((string) ($val ?? '—'))) !!}</td>
            </tr>
        @endforeach
    </table>

    @if ($specimens->isNotEmpty())
        <div class="section">Muestras obtenidas</div>
        <table class="grid">
            <tr><th>Código</th><th>Sitio</th><th>Lateralidad</th><th>Fijador</th><th>Cilindros</th></tr>
            @foreach ($specimens as $sp)
                <tr @if ($sp->isVoided()) style="color:#9ca3af;" @endif>
                    <td class="mono">@if ($sp->isVoided())<s>{{ $sp->code }}</s>@else{{ $sp->code }}@endif</td>
                    <td>{{ $sp->site }}@if ($sp->isVoided())<br><span style="color:#be123c; font-weight:bold;">ANULADA</span>: {{ $sp->void_reason }}@endif</td>
                    <td>{{ BiopsyProcedure::LATERALITIES[$sp->laterality] ?? '—' }}</td>
                    <td>{{ BiopsySpecimen::FIXATIVES[$sp->fixative] ?? $sp->fixative }}</td>
                    <td>{{ $sp->cores ?? '—' }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    @if ($result)
        <div class="section">Resultado histopatológico</div>
        <table class="grid">
            <tr>
                <td width="26%"><span class="label">Categoría</span></td>
                <td><strong>{{ PathologyResult::CATEGORIES[$result->category] ?? $result->category }}</strong></td>
            </tr>
            <tr>
                <td><span class="label">Diagnóstico</span></td>
                <td>{!! nl2br(e($result->diagnosis)) !!}</td>
            </tr>
            <tr>
                <td><span class="label">Patólogo / reporte</span></td>
                <td>{{ $result->pathologist_name }} · {{ $result->lab_report_number ?? 's/n' }} del {{ $result->reported_on?->format('d/m/Y') }}</td>
            </tr>
        </table>
    @endif

    @if ($correlation)
        <div class="section">Correlación radio-patológica</div>
        <table class="grid">
            <tr>
                <td width="26%"><span class="label">Concordancia</span></td>
                <td><strong>{{ RadpathCorrelation::CONCORDANCE[$correlation->concordance] ?? $correlation->concordance }}</strong>{{ $correlation->final_category ? ' · categoría final '.($procedure->prior_classification_system ? $procedure->prior_classification_system.' ' : '').$correlation->final_category : '' }}</td>
            </tr>
            <tr>
                <td><span class="label">Recomendación</span></td>
                <td>{{ RadpathCorrelation::RECOMMENDATIONS[$correlation->recommendation] ?? $correlation->recommendation }}{{ $correlation->follow_up_due_on ? ' · antes del '.$correlation->follow_up_due_on->format('d/m/Y') : '' }}</td>
            </tr>
            @if ($correlation->rationale)
                <tr>
                    <td><span class="label">Justificación</span></td>
                    <td>{!! nl2br(e($correlation->rationale)) !!}</td>
                </tr>
            @endif
            <tr>
                <td><span class="label">Firma</span></td>
                <td>{{ $correlation->signer?->name }} · {{ $correlation->signed_at->format('d/m/Y H:i') }} · versión {{ $correlation->version }}@if ($correlationSealHash) · folio de integridad <span class="mono">{{ strtoupper(substr($correlationSealHash, 0, 16)) }}</span>@endif</td>
            </tr>
        </table>
    @endif

    <!-- Firma del médico que realizó el procedimiento (NOM-004: nombre, cédula, fecha) -->
    <table class="signatures">
        <tr>
            <td>
                <div class="sign-space"></div>
                <div class="sign-line"></div>
                <p class="sign-name">{{ $signer?->name ?? 'Médico radiólogo' }}</p>
                @if ($signer?->specialty)<p class="sign-meta">{{ $signer->specialty }}</p>@endif
                @if ($signer?->professional_id)<p class="sign-meta">Cédula profesional: {{ $signer->professional_id }}</p>@endif
                @if ($signer?->specialty_professional_id)<p class="sign-meta">Cédula de especialidad: {{ $signer->specialty_professional_id }}</p>@endif
                @if ($note->finalized_at)
                    <p class="sign-meta">Finalizada el {{ $note->finalized_at->format('d/m/Y H:i') }} · versión {{ $note->version }}</p>
                @endif
                @if ($sealHash)
                    <div class="seal"><strong>SELLO ELECTRÓNICO</strong><br>Folio de integridad <span class="mono">{{ strtoupper(substr($sealHash, 0, 16)) }}</span></div>
                @endif
            </td>
        </tr>
    </table>
</body>
</html>
