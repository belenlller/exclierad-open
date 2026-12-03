@php($brand = brand())
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Créditos de las imágenes · {{ $brand['product'] }}</title>
  <link rel="icon" href="{{ $brand['favicon_url'] }}">
  <style>
    :root { --p: {{ $brand['color_primary'] }}; --n: {{ $brand['color_nav'] }}; }
    body { margin: 0; font: 15px/1.6 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; color: #0f172a; background: #f8fafc; }
    header { background: var(--n); color: #fff; padding: 1.25rem 1rem; }
    header .in, main { max-width: 56rem; margin: 0 auto; }
    h1 { font-size: 1.5rem; margin: .25rem 0 0; } h2 { font-size: 1.05rem; margin: 1.75rem 0 .5rem; color: var(--n); }
    main { padding: 1rem 1rem 4rem; }
    .aviso { background: #fff7ed; border: 1px solid #fdba74; border-radius: 10px; padding: .9rem 1.1rem; }
    .card { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: .9rem 1.1rem; margin-bottom: .75rem; }
    .card h3 { margin: 0 0 .15rem; font-size: 1rem; } .uso { color: #475569; font-size: .92em; margin: 0 0 .4rem; }
    .cita { font-size: .9em; margin: .25rem 0; } .ack { font-size: .85em; color: #475569; margin: .25rem 0 0; }
    .lic { display: inline-block; font-size: .8em; font-weight: 600; border: 1px solid #cbd5e1; border-radius: 999px; padding: 0 .5rem; margin-right: .35rem; }
    a { color: var(--p); } ul { padding-left: 1.2rem; } li { margin: .2rem 0; }
  </style>
</head>
<body>
<header><div class="in">
  <div>{{ $brand['product'] }}</div>
  <h1>Créditos de las imágenes de demostración</h1>
</div></header>
<main>
  <p class="aviso">Las imágenes DICOM de esta demostración son de colecciones públicas de investigación de
    <strong>The Cancer Imaging Archive (TCIA)</strong>, descargadas de <strong>NCI Imaging Data Commons (IDC)</strong>,
    con licencias <a href="https://creativecommons.org/licenses/by/4.0/" rel="noopener">CC BY 4.0</a> y
    <a href="https://creativecommons.org/licenses/by/3.0/" rel="noopener">CC BY 3.0</a>, que permiten usarlas y
    mostrarlas dando el crédito que sigue. Ninguna imagen es de un paciente atendido con este sistema.</p>

  <h2>Cambios sobre el material original</h2>
  <div class="card" id="adaptaciones">
    <ul>
      <li><strong>Ilustración para paciente (mastografía).</strong> A partir de una zona de la mastografía de la
        colección CMMD, el sistema puede generar con inteligencia artificial una ilustración de cómo suele verse un
        tipo de hallazgo en distintas etapas. Esa ilustración es <strong>material adaptado</strong> de la imagen
        original: solo cambia la zona marcada, lleva en sus propios píxeles el rótulo «Ilustración generada», no es un
        diagnóstico y no describe a la persona de la imagen.</li>
      <li>En el PACS del demo, los datos de paciente y de estudio de los encabezados (nombre, identificador, fecha de
        nacimiento, fecha, número de acceso y descripción) se cambiaron por los de pacientes ficticios, para que cada
        estudio aparezca en la agenda y en el expediente de uno de ellos.</li>
      <li>Los visitantes pueden agregar anotaciones, mediciones, imágenes clave y capturas: son cambios sobre el
        material original y se borran en cada limpieza del demo.</li>
      <li>Se agregó un informe en PDF encapsulado, ficticio y sin valor clínico, hecho para este demo con los
        identificadores anonimizados de RIDER Lung CT.</li>
      <li>Por la política de uso de TCIA, en ningún material se intenta identificar a las personas ni se muestran
        reconstrucciones 3D del rostro.</li>
    </ul>
  </div>

  <h2>Colecciones</h2>
  @foreach ($colecciones as $c)
    <div class="card">
      <h3>{{ $c['coleccion'] }}</h3>
      <p class="uso">{{ $c['uso'] }}</p>
      <p>@foreach ($c['licencias'] as [$nombre, $url])<a class="lic" href="{{ $url }}" rel="noopener">{{ $nombre }}</a>@endforeach
        <a href="{{ $c['pagina'] }}" rel="noopener">Página de la colección</a></p>
      <p class="cita">{{ $c['cita'] }} <a href="{{ $c['doi'] }}" rel="noopener">{{ $c['doi'] }}</a></p>
      @if ($c['agradecimiento'])<p class="ack">Agradecimiento que pide la colección: «{{ $c['agradecimiento'] }}»</p>@endif
    </div>
  @endforeach

  <h2>Repositorio y medio de descarga</h2>
  <div class="card">
    <ul>
      @foreach ($repositorios as [$cita, $url])
        <li>{{ $cita }} @if ($url)<a href="{{ $url }}" rel="noopener">{{ $url }}</a>@endif</li>
      @endforeach
    </ul>
    <p>Política de uso de TCIA: <a href="https://www.cancerimagingarchive.net/data-usage-policies-and-restrictions/" rel="noopener">cancerimagingarchive.net/data-usage-policies-and-restrictions</a>.</p>
  </div>

  <p><a href="/">Volver al inicio</a></p>
</main>
</body>
</html>
