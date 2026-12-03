<!DOCTYPE html>
{{-- Magic-link de acceso al portal de resultados solicitado por el paciente. Sobrio, sin gradientes (DESIGN-SYSTEM). Impresos v2: encabezado y pie comunes de la marca. --}}
@php
    // Marca del centro (config/brand.php): nombre, color primario y su texto legible.
    $b = brand();
    $primary = $b['color_primary'];
    $onPrimary = $b['primary_foreground'];
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Su enlace de acceso a resultados</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f3f4f6; font-family: Helvetica, Arial, sans-serif; color: #111827;">
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #f3f4f6; padding: 24px 0;">
        <tr>
            <td align="center">
                <table width="560" cellpadding="0" cellspacing="0" style="background-color: #ffffff; border: 1px solid #e5e7eb; border-radius: 8px;">
                    @include('emails.partials.encabezado', ['b' => $b])
                    <tr>
                        <td style="padding: 28px 32px; font-size: 14px; line-height: 1.6;">
                            <p style="margin: 0 0 16px 0;">Estimado(a) <strong>{{ $patientName }}</strong>:</p>
                            <p style="margin: 0 0 16px 0;">
                                Recibimos una solicitud para acceder a sus resultados en el portal de
                                {{ $b['clinic_name'] }}. Ingrese de forma segura con el siguiente enlace
                                (personal e intransferible, válido hasta el
                                <strong>{{ $expiresAt->format('d/m/Y') }} a las {{ $expiresAt->format('H:i') }}</strong>):
                            </p>
                            <table cellpadding="0" cellspacing="0" style="margin: 0 auto 20px auto;">
                                <tr>
                                    <td style="background-color: {{ $primary }}; border-radius: 6px;">
                                        <a href="{{ $portalUrl }}" style="display: inline-block; padding: 11px 24px; color: {{ $onPrimary }}; font-size: 14px; font-weight: bold; text-decoration: none;">
                                            Ver mis resultados en línea
                                        </a>
                                    </td>
                                </tr>
                            </table>
                            <p style="margin: 0 0 16px 0; font-size: 12px; color: #4b5563;">
                                Si el botón no funciona, copie y pegue esta dirección en su navegador:<br>
                                <a href="{{ $portalUrl }}" style="color: #111827; word-break: break-all;">{{ $portalUrl }}</a>
                            </p>
                            <p style="margin: 0; font-size: 12px; color: #4b5563;">
                                Si usted no solicitó este enlace, puede ignorar este correo: nadie puede
                                acceder a sus resultados sin él. Por favor no responda a este mensaje;
                                fue generado automáticamente.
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
