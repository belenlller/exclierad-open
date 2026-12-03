<!DOCTYPE html>
{{--
    «Nota médica» de la sesión de hemodiálisis (dompdf, carta vertical). Impresos v2: membrete, pie y
    estilos comunes de resources/views/impresos/:
     - Membrete fijo en cada hoja: logotipo y datos de la SEDE (o de la marca), razón social; lugar y
       fecha de la sesión, folio, hora de emisión; ficha del paciente y de la sesión.
     - Pie fijo en cada hoja: domicilio, teléfonos, horario, web, licencia sanitaria, responsable
       sanitario con su especialidad y cédulas, aviso de privacidad corto y folio. Sin QR ni credenciales
       (la nota no se entrega por el portal). «Página X de Y» lo estampa App\Support\Impresos\Pdf.
     - Cuerpo en este orden: evolución de hemodiálisis, prescripción (tiempo,
       temperatura, dializante, bicarbonato, filtro, QB, QD, conductividad, pre-stop, anticoagulación,
       ultrafiltración, pesos, ganancia interdialítica, peso seco, TA inicial, SpO2, glucemia),
       desarrollo de la sesión, pronóstico y «Elaboró».
     - Firmas: enfermería («Elaboró») y médico con especialidad, cédulas y el SELLO electrónico
       (SHA-256 encadenado, NOM-004) de la nota cerrada.
    Todo dato del centro sale de la marca y de la sede (PrintBrand): nada de ninguna empresa en el
    código. Sesión registrada fuera del módulo: su nota previa como texto ($legacy), nunca HTML.
--}}
@use('App\Models\HemodialysisNote')
@php
    $doc = $doc ?? \App\Support\Impresos\PrintBrand::for($study->branch);
    $n = $note;

    // Lugar y fecha: los de la sesión (la nota documenta ese día), no los de la impresión.
    $sessionDate = $session?->session_date ? \Carbon\Carbon::parse($session->session_date) : \Carbon\Carbon::parse($study->study_date);

    $patientName = trim("{$patient->paternal_last_name} {$patient->maternal_last_name} {$patient->first_name}");
    $birthDate = $patient->birth_date ? \Carbon\Carbon::parse($patient->birth_date)->format('d/m/Y') : null;
    // El sexo llega como «M»/«F» o como palabra («Masculino»).
    $sexLabel = match (mb_strtoupper(trim((string) $patient->gender))) {
        'M', 'H', 'MASCULINO', 'HOMBRE' => 'Masculino',
        'F', 'FEMENINO', 'MUJER' => 'Femenino',
        default => 'N/D',
    };
    $folio = 'HD-'.$study->id.($n ? ' · versión '.$n->version : '');

    $fmt = fn ($v, $suffix = '') => ($v === null || $v === '') ? '—' : $v.$suffix;
    $bp = fn ($sys, $dia) => $sys ? "{$sys}/{$dia} mmHg" : '—';
    // Firma en el disco privado (o la pública de antes), igual que el PDF de interpretación (MF-01).
    $signatureImage = fn ($user) => \App\Support\UserSignature::dataUri($user);
    // Peso postdiálisis calculado (plantilla anterior): prediálisis menos la UF programada.
    $calculatedPost = ($n && $n->pre_weight_kg !== null && $n->uf_goal_ml !== null)
        ? number_format((float) $n->pre_weight_kg - $n->uf_goal_ml / 1000, 2) : null;
    $lost = ($n && $n->pre_weight_kg !== null && $n->post_weight_kg !== null)
        ? number_format((float) $n->pre_weight_kg - (float) $n->post_weight_kg, 2) : null;
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Nota médica {{ $folio }} - {{ $doc->name() }}</title>
    {{-- headH al alto del membrete en su peor caso: logotipo, contacto en dos renglones y el renglón
         «Sesión» de la ficha partido en dos (puesto con máquina). Con 160 el título «Evolución de
         hemodiálisis» se encimaba con la ficha (BX). Ficha, rejillas y firmas más compactas para que una
         nota completa siga cabiendo en una hoja, sin una segunda con solo las firmas (BM-12). --}}
    @include('impresos.estilos', ['doc' => $doc, 'headH' => 188, 'footH' => 96, 'base' => 10])
    <style>
        .ficha td { padding: 2px 6px; }
        .doc-underline { margin-bottom: 8px; }
        .section { margin: 6px 0 3px; }
        .grid { margin-bottom: 5px; }
        .grid td, .grid th { padding: 2px 6px; }
        .signatures { margin-top: 6px; }
        .sign-space { height: 22px; }
        .signatures td.seal-line { width: 100%; text-align: center; padding-top: 4px; }
    </style>
</head>
<body>

    <!-- Membrete: sede + ficha del paciente y de la sesión (fijo en cada hoja) -->
    <div id="membrete">
        @include('impresos.membrete', [
            'doc' => $doc,
            'docType' => 'Nota médica',
            'docMeta' => [$doc->placeAndDate($sessionDate), 'Folio '.$folio],
            'emitidoAt' => $emitidoAt ?? now(),
        ])
        <table class="ficha">
            <tr>
                <td class="k">Paciente</td>
                <td width="40%"><strong>{{ $patientName }}</strong> <span class="mono">(#{{ $patient->id }})</span></td>
                <td class="k">Nacimiento / edad</td>
                <td width="28%">{{ $birthDate ?? 'N/D' }}{{ $patient->age !== null ? ' · '.$patient->age.' años' : '' }} · {{ $sexLabel }}</td>
            </tr>
            <tr>
                <td class="k">Servicio</td>
                <td>{{ $study->studyTypes->pluck('name')->implode(', ') }}</td>
                <td class="k">Convenio</td>
                <td>{{ $study->payer?->name ?? '—' }}</td>
            </tr>
            <tr>
                <td class="k">Sesión</td>
                <td>{{ $sessionDate->format('d/m/Y') }}@if ($shiftLabel) · {{ $shiftLabel }}@endif @if ($session?->station) · {{ $session->station->name }}@if ($session->station->machine) ({{ $session->station->machine }})@endif @endif</td>
                <td class="k">Médico tratante</td>
                <td>{{ $study->radiologist?->name ?? '—' }}</td>
            </tr>
        </table>
    </div>

    <!-- Pie: datos sanitarios de la sede y aviso de privacidad (fijo en cada hoja). Sin QR ni credenciales. -->
    <div id="pie">
        @include('impresos.pie', [
            'doc' => $doc,
            'folioLine' => 'Folio '.$folio.(($seal ?? null) ? ' · folio de integridad '.strtoupper(substr($seal->seal_hash, 0, 16)) : ''),
        ])
    </div>

    <h1 class="doc-title">Evolución de hemodiálisis</h1>
    {{-- Sin subtítulo: el servicio ya va en la ficha del membrete (ahorra espacio para las firmas, BM-12). --}}
    <div class="doc-underline"></div>

    @if ($n && ! $n->is_current)
        <div class="banner">VERSIÓN {{ $n->version }} SUSTITUIDA POR UNA POSTERIOR: se imprime para consulta del historial</div>
    @elseif ($n && ! $n->isClosed())
        <div class="banner">{{ $n->isNurseSigned() ? 'PENDIENTE DE FIRMA MÉDICA' : 'BORRADOR SIN FIRMAS' }}: sin validez clínica hasta que el médico la cierre</div>
    @endif

    @if ($n)
        <div class="section">Prescripción</div>
        <table class="grid">
            <tr><th>Tiempo</th><th>Temperatura</th><th>Dializante</th><th>Bicarbonato</th><th>Filtro (reúso)</th></tr>
            <tr>
                <td class="mono">{{ $fmt($n->prescribed_minutes, ' min') }}</td>
                <td class="mono">{{ $fmt($n->dialysate_temp_c, ' °C') }}</td>
                <td>{{ $fmt($n->dialysate) }}</td>
                <td class="mono">{{ $fmt($n->bicarbonate_mmol, ' mmol/L') }}</td>
                <td>{{ $fmt($n->filter) }}@if ($n->filter_reuse !== null) ({{ $n->filter_reuse }})@endif</td>
            </tr>
        </table>
        <table class="grid">
            <tr><th>Flujo sanguíneo (QB)</th><th>Flujo dializante (QD)</th><th>Conductividad</th><th>Anticoagulación</th><th>Heparina inicial / mant.</th><th>Pre-stop</th></tr>
            <tr>
                <td class="mono">{{ $fmt($n->qb_ml_min, ' ml/min') }}</td>
                <td class="mono">{{ $fmt($n->qd_ml_min, ' ml/min') }}</td>
                <td class="mono">{{ $fmt($n->conductivity_ms, ' mS/cm') }}</td>
                <td>{{ HemodialysisNote::ANTICOAGULATION[$n->anticoagulation] ?? '—' }}</td>
                <td class="mono">{{ $fmt($n->heparin_initial_ui, ' UI') }} / {{ $fmt($n->heparin_maintenance_ui, ' UI/h') }}</td>
                <td class="mono">{{ $fmt($n->heparin_prestop_min, ' min') }}</td>
            </tr>
        </table>
        <table class="grid">
            <tr><th>Ultrafiltración</th><th>Peso prediálisis</th><th>Peso postdiálisis previo</th><th>Ganancia interdialítica</th><th>Peso postdiálisis calculado</th><th>Peso seco</th></tr>
            <tr class="mono">
                <td>{{ $fmt($n->uf_goal_ml, ' ml') }}</td>
                <td>{{ $fmt($n->pre_weight_kg, ' kg') }}</td>
                <td>{{ $fmt($n->previous_post_weight_kg, ' kg') }}</td>
                <td>{{ $fmt($n->interdialytic_gain_kg, ' kg') }}</td>
                <td>{{ $fmt($calculatedPost, ' kg') }}</td>
                <td>{{ $fmt($n->dry_weight_kg, ' kg') }}</td>
            </tr>
        </table>
        <table class="grid">
            <tr><th>TA inicial</th><th>FC inicial</th><th>Temperatura</th><th>SpO2</th><th>Glucemia capilar</th><th>Acceso vascular</th></tr>
            <tr>
                <td class="mono">{{ $bp($n->pre_bp_sys, $n->pre_bp_dia) }}</td>
                <td class="mono">{{ $fmt($n->pre_hr, ' lpm') }}</td>
                <td class="mono">{{ $fmt($n->pre_temp_c, ' °C') }}</td>
                <td class="mono">{{ $fmt($n->pre_spo2, ' %') }}</td>
                <td class="mono">{{ $fmt($n->capillary_glucose, ' mg/dL') }}</td>
                <td>{{ HemodialysisNote::ACCESS_TYPES[$n->access_type] ?? '—' }}@if ($n->access_site), {{ $n->access_site }}@endif @if ($n->access_notes)<br><span class="muted">{{ $n->access_notes }}</span>@endif</td>
            </tr>
        </table>

        <div class="section">Desarrollo de la sesión</div>
        <table class="grid">
            <tr><th>Conexión</th><th>Desconexión</th><th>Tiempo efectivo</th><th>UF obtenida</th><th>Peso postdiálisis</th><th>Peso perdido</th><th>TA / FC final</th></tr>
            <tr class="mono">
                <td>{{ $fmt($n->started_at) }}</td>
                <td>{{ $fmt($n->ended_at) }}</td>
                <td>{{ $fmt($n->actual_minutes, ' min') }}</td>
                <td>{{ $fmt($n->uf_real_ml, ' ml') }}</td>
                <td>{{ $fmt($n->post_weight_kg, ' kg') }}</td>
                <td>{{ $fmt($lost, ' kg') }}</td>
                <td>{{ $bp($n->post_bp_sys, $n->post_bp_dia) }} · {{ $fmt($n->post_hr, ' lpm') }}</td>
            </tr>
        </table>
        @if (! empty($n->intra_controls))
            <table class="grid">
                <tr><th>Control</th><th>TA</th><th>FC</th><th>QB</th><th>Presión venosa</th><th>Nota</th></tr>
                @foreach ($n->intra_controls as $c)
                    <tr>
                        <td class="mono">{{ $c['hora'] }}</td>
                        <td class="mono">{{ $bp($c['ta_sys'] ?? null, $c['ta_dia'] ?? null) }}</td>
                        <td class="mono">{{ $fmt($c['fc'] ?? null) }}</td>
                        <td class="mono">{{ $fmt($c['qb'] ?? null) }}</td>
                        <td class="mono">{{ $fmt($c['pv'] ?? null) }}</td>
                        <td>{{ $c['nota'] ?? '' }}</td>
                    </tr>
                @endforeach
            </table>
        @endif
        <table class="grid">
            <tr>
                <td width="20%"><span class="label">Incidencias</span></td>
                <td>
                    {{ ! empty($n->incidents) ? implode(', ', array_map(fn ($k) => HemodialysisNote::INCIDENTS[$k] ?? $k, $n->incidents)) : 'Sin incidencias' }}
                    @if ($n->incident_notes)<br>{!! nl2br(e($n->incident_notes)) !!}@endif
                </td>
            </tr>
            @if ($n->nursing_notes)
                <tr>
                    <td><span class="label">Observaciones de enfermería</span></td>
                    <td>{!! nl2br(e($n->nursing_notes)) !!}</td>
                </tr>
            @endif
        </table>

        <div class="section">Evolución</div>
        <div>{!! $n->medical_evolution ? nl2br(e($n->medical_evolution)) : '—' !!}</div>
        @if ($n->medical_plan)
            <div class="section">Indicaciones</div>
            <div>{!! nl2br(e($n->medical_plan)) !!}</div>
        @endif
        <div class="section">Pronóstico</div>
        <div>{{ $fmt($n->prognosis) }}</div>
        @if ($n->correction_reason)
            <p class="small muted" style="margin-top:8px;">Versión {{ $n->version }}, corrección: {{ $n->correction_reason }}</p>
        @endif

        <!-- Firmas: «Elaboró» (enfermería) y médico con sus cédulas y el sello electrónico de la nota -->
        @php
            $nurse = $n->nurseSigner;
            $doctor = $n->physicianSigner;
        @endphp
        <table class="signatures">
            <tr>
                <td>
                    @if ($n->nurse_signed_at && ($img = $signatureImage($nurse)))
                        <img src="{{ $img }}" style="height: 56px;" alt="Firma">
                    @else
                        <div class="sign-space"></div>
                    @endif
                    <div class="sign-line"></div>
                    <p class="sign-name">{{ $n->nurse_signed_at ? $nurse?->name : 'Sin firma' }}</p>
                    <p class="sign-meta">Elaboró: enfermería</p>
                    @if ($n->nurse_signed_at && $nurse?->professional_id)
                        <p class="sign-meta">Cédula profesional: {{ $nurse->professional_id }}</p>
                    @endif
                    @if ($n->nurse_signed_at)
                        <p class="sign-meta">Firmó el {{ $n->nurse_signed_at->format('d/m/Y H:i') }}</p>
                    @endif
                </td>
                <td>
                    @if ($n->physician_signed_at && ($img = $signatureImage($doctor)))
                        <img src="{{ $img }}" style="height: 56px;" alt="Firma del médico">
                    @else
                        <div class="sign-space"></div>
                    @endif
                    <div class="sign-line"></div>
                    <p class="sign-name">{{ $n->physician_signed_at ? $doctor?->name : 'Sin firma médica' }}</p>
                    @if ($n->physician_signed_at)
                        @if ($doctor?->specialty)<p class="sign-meta">{{ $doctor->specialty }}</p>@endif
                        @if ($doctor?->professional_id || $doctor?->specialty_professional_id)
                            <p class="sign-meta">{{ implode(' · ', array_filter([
                                $doctor?->professional_id ? 'Cédula profesional: '.$doctor->professional_id : null,
                                $doctor?->specialty_professional_id ? 'Cédula de especialidad: '.$doctor->specialty_professional_id : null,
                            ])) }}</p>
                        @endif
                        <p class="sign-meta">Firmó el {{ $n->physician_signed_at->format('d/m/Y H:i') }}</p>
                    @else
                        <p class="sign-meta">Médico tratante</p>
                    @endif
                </td>
            </tr>
            @if ($n->physician_signed_at && ($seal ?? null))
                <tr>
                    <td colspan="2" class="seal-line">
                        <div class="seal">
                            <strong>SELLO ELECTRÓNICO</strong> · Folio de integridad <span class="mono">{{ strtoupper(substr($seal->seal_hash, 0, 16)) }}</span>
                            · Sellado el {{ $seal->sealed_at->format('d/m/Y H:i') }} · SHA-256 · versión {{ $n->version }}
                        </div>
                    </td>
                </tr>
            @endif
        </table>
    @else
        <div class="banner info">NOTA PREVIA (REGISTRADA FUERA DEL MÓDULO): se reproduce como texto</div>
        @foreach ($legacy as $l)
            @if (count($legacy) > 1)<div class="section">{{ $l['type'] ?? 'Nota de la sesión' }}</div>@endif
            <div>{!! nl2br(e($l['text'])) !!}</div>
            <p class="small muted" style="margin-top:10px;">
                Elaboró: {{ $l['author'] ?? 'N/D' }}@if ($l['approved_at']) · aprobada el {{ \Carbon\Carbon::parse($l['approved_at'])->format('d/m/Y H:i') }}@endif
                · registrada fuera del módulo.
            </p>
        @endforeach
    @endif
</body>
</html>
