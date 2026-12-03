@php($brand = brand())
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Acerca de este demo · {{ $brand['clinic_name'] }}</title>
  <link rel="icon" href="{{ $brand['favicon_url'] }}">
  <style>
    :root { --p: {{ $brand['color_primary'] }}; --n: {{ $brand['color_nav'] }}; }
    body { margin: 0; font: 15px/1.6 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; color: #0f172a; background: #f8fafc; }
    header { background: var(--n); color: #fff; padding: 1.25rem 1rem; }
    header .in, main { max-width: 52rem; margin: 0 auto; }
    header img { max-height: 48px; max-width: 220px; background: #fff; border-radius: 6px; padding: 4px 8px; }
    h1 { font-size: 1.5rem; margin: .5rem 0 0; } h2 { font-size: 1.05rem; margin: 1.75rem 0 .5rem; color: var(--n); }
    main { padding: 1rem 1rem 4rem; }
    .aviso { background: #fff7ed; border: 1px solid #fdba74; border-radius: 10px; padding: 1rem 1.1rem; }
    .card { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: .9rem 1.1rem; }
    ul { padding-left: 1.2rem; } li { margin: .2rem 0; } a { color: var(--p); }
    code { background: #f1f5f9; padding: .05rem .3rem; border-radius: 4px; font-size: .9em; }
    table { border-collapse: collapse; width: 100%; } td, th { text-align: left; padding: .35rem .5rem; border-bottom: 1px solid #e2e8f0; font-size: .92em; }
  </style>
</head>
<body>
<header><div class="in">
  @if ($brand['logo_url'] ?? null)<img src="{{ $brand['logo_url'] }}" alt="{{ $brand['clinic_name'] }}">@endif
  <h1>Acerca de este demo · {{ $brand['clinic_name'] }}</h1>
</div></header>
<main>
  <p class="aviso"><strong>Demostración no oficial</strong> preparada por Exclie con información tomada de sitios web y
    fuentes públicas del centro. No contiene información privada ni de operaciones reales: todos los pacientes, médicos,
    estudios y resultados son ficticios. Imágenes DICOM de conjuntos públicos de investigación (ver créditos). El centro
    puede pedir que este demo se retire en cualquier momento escribiendo a
    <a href="mailto:{{ config('demo.privacy_email') }}">{{ config('demo.privacy_email') }}</a>; se retira el mismo día.</p>

  <h2>Qué es</h2>
  <div class="card">
    <p>Un recorrido del sistema de imagen (RIS-PACS) de Exclie con la marca de <strong>{{ $brand['clinic_name'] }}</strong>:
      agenda y recepción, lista de trabajo del técnico, interpretación y firma del radiólogo, visor DICOM, portal del paciente
      con enlace seguro de un solo uso y conexión a la red de salud (nodo FHIR R4 de solo lectura con consentimiento del paciente).</p>
    <p>La marca (nombre, logotipo, colores, sucursales y lista de estudios) se tomó de fuentes públicas del centro. Los precios
      son ilustrativos.</p>
    @if (count($fuentes))
      <ul>@foreach ($fuentes as $f)<li>{{ $f }}</li>@endforeach</ul>
    @endif
  </div>

  <h2>Datos ficticios</h2>
  <div class="card">
    <ul>
      <li>Pacientes, médicos, estudios, interpretaciones y cobros son inventados (nombres generados al azar y una «ciudad»
        ficticia compartida por todos los demos de la red).</li>
      <li>Las CURP cumplen la estructura y el dígito verificador, pero no corresponden a personas verificadas.
        <strong>Validación de CURP con RENAPO simulada en esta demostración.</strong></li>
      <li>Ningún dato viene de los sistemas del centro ni de otro cliente de Exclie.</li>
    </ul>
  </div>

  <h2>Créditos de las imágenes</h2>
  <div class="card">
    @if (count($creditos))
      <table><tr><th>Colección</th><th>Licencia</th></tr>
        @foreach ($creditos as $c)
          <tr><td>@if ($c['url'])<a href="{{ $c['url'] }}" rel="noopener">{{ $c['coleccion'] }}</a>@else{{ $c['coleccion'] }}@endif</td><td>{{ $c['licencia'] }}</td></tr>
        @endforeach
      </table>
      <p>Datos de The Cancer Imaging Archive (TCIA), re-etiquetados a pacientes ficticios. Clark K, et al. The Cancer
        Imaging Archive (TCIA): Maintaining and Operating a Public Information Repository. J Digit Imaging 2013;26(6):1045-57.</p>
    @else
      <p>Este demo no tiene imágenes DICOM cargadas.</p>
    @endif
  </div>

  <h2>Retiro y contacto</h2>
  <div class="card">
    <p>Si usted representa a {{ $brand['clinic_name'] }} y quiere que este demo se retire o se corrija, escriba a
      <a href="mailto:{{ config('demo.privacy_email') }}">{{ config('demo.privacy_email') }}</a>. Se retira el mismo día.</p>
    @if (config('demo.network_url'))
      <p><a href="{{ config('demo.network_url') }}">Ver la red de demostración completa</a></p>
    @endif
    @if (config('demo.lab_url'))
      <p><a href="{{ config('demo.lab_url') }}">Laboratorio del centro en la red de demostración</a></p>
    @endif
  </div>
  <p><a href="/">Volver al inicio de sesión</a></p>
</main>
</body>
</html>
