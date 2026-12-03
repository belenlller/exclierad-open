<!DOCTYPE html>
{{-- Matriz 2, renglón 33: baja de los avisos de estatus. Se confirma con un botón (POST firmado) para
     que los escáneres de enlaces del correo no den de baja a nadie solo por abrir el enlace. --}}
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Avisos de estatus · {{ brand('clinic_name') }}</title>
</head>
<body style="margin: 0; background: #f8fafc; font-family: Helvetica, Arial, sans-serif; color: #0f172a;">
    <main style="max-width: 460px; margin: 64px auto; background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 28px;">
        <h1 style="font-size: 18px; margin: 0 0 12px;">{{ brand('clinic_name') }}</h1>
        @if ($done)
            <p style="font-size: 14px; line-height: 1.6;">Listo. Ya no recibirá avisos de estatus de los estudios que refiere.</p>
        @else
            <p style="font-size: 14px; line-height: 1.6;">¿Desea dejar de recibir los avisos automáticos de estatus de los estudios que refiere?</p>
            <form method="POST" action="{{ $action }}">
                @csrf
                <button type="submit" style="background: #0d9488; color: #fff; border: 0; border-radius: 6px; padding: 9px 14px; font-size: 14px; cursor: pointer;">Darme de baja</button>
            </form>
        @endif
    </main>
</body>
</html>
