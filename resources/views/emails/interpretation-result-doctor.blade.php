<!DOCTYPE html>
{{-- PA-08: copia del reporte al médico que envía. PDF «carta al médico»
     adjunto; sin el enlace del portal, que es personal del paciente. Encabezado y pie comunes de la marca. --}}
@php
    $b = brand();
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reporte de su paciente</title>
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
                            <p style="margin: 0 0 16px 0;">
                                Le enviamos el reporte del estudio <strong>{{ $studyTypeName }}</strong> de su paciente
                                <strong>{{ $patientName }}</strong>, realizado el {{ \Carbon\Carbon::parse($studyDate)->format('d/m/Y') }}.
                                Encontrará el reporte firmado en el documento PDF adjunto.
                            </p>
                            <p style="margin: 0; font-size: 12px; color: #4b5563;">
                                Este correo contiene datos personales sensibles del paciente: es para uso exclusivo de su
                                atención médica. Por favor no responda a este correo; fue generado automáticamente.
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
