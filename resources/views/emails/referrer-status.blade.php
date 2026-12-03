<!DOCTYPE html>
{{-- Matriz 2, renglón 33: estatus de los estudios para el médico remitente. Solo lo indispensable:
     folio, fecha, servicio, estatus e iniciales del paciente. Sin informe ni diagnósticos. Con baja. --}}
@php
    $b = brand();
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Estatus de estudios</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f3f4f6; font-family: Helvetica, Arial, sans-serif; color: #111827;">
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #f3f4f6; padding: 24px 0;">
        <tr>
            <td align="center">
                <table width="560" cellpadding="0" cellspacing="0" style="background-color: #ffffff; border: 1px solid #e5e7eb; border-radius: 8px;">
                    @include('emails.partials.encabezado', ['b' => $b])
                    <tr>
                        <td style="padding: 28px 32px; font-size: 14px; line-height: 1.6;">
                            <p style="margin: 0 0 16px 0;">{{ $doctorName !== '' ? \App\Support\DoctorTitle::address($doctorName) : 'Estimado(a) médico' }}:</p>
                            <p style="margin: 0 0 16px 0; white-space: pre-line;">{{ $intro }}</p>
                            <table width="100%" cellpadding="6" cellspacing="0" style="border-collapse: collapse; font-size: 13px;">
                                <tr style="background-color: #f8fafc; text-align: left;">
                                    <th style="border-bottom: 1px solid #e5e7eb;">Folio</th>
                                    <th style="border-bottom: 1px solid #e5e7eb;">Fecha</th>
                                    <th style="border-bottom: 1px solid #e5e7eb;">Paciente</th>
                                    <th style="border-bottom: 1px solid #e5e7eb;">Estudio</th>
                                    <th style="border-bottom: 1px solid #e5e7eb;">Estatus</th>
                                </tr>
                                @foreach ($rows as $r)
                                <tr>
                                    <td style="border-bottom: 1px solid #f1f5f9; font-family: monospace;">{{ $r['folio'] }}</td>
                                    <td style="border-bottom: 1px solid #f1f5f9;">{{ $r['date'] }}</td>
                                    <td style="border-bottom: 1px solid #f1f5f9;">{{ $r['initials'] }}</td>
                                    <td style="border-bottom: 1px solid #f1f5f9;">{{ $r['services'] }}</td>
                                    <td style="border-bottom: 1px solid #f1f5f9;"><strong>{{ $r['status_label'] }}</strong></td>
                                </tr>
                                @endforeach
                            </table>
                            <p style="margin: 16px 0 0 0; font-size: 12px; color: #4b5563;">
                                Por privacidad, este aviso no incluye resultados ni el nombre completo del paciente. Correo
                                automático; por favor no lo responda.
                            </p>
                            <p style="margin: 8px 0 0 0; font-size: 12px; color: #4b5563;">
                                Si ya no desea recibir estos avisos, <a href="{{ $unsubscribeUrl }}" style="color: #0f766e;">dese de baja aquí</a>.
                            </p>
                        </td>
                    </tr>
                    @include('emails.partials.pie', ['b' => $b])
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
