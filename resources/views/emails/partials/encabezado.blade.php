{{--
    Encabezado común de los correos (tablas y estilos en línea: Gmail y Outlook). Logotipo en PNG de la
    marca (logo_email_url) o el nombre en el color primario; debajo, el lema de la marca (tagline), nunca
    un giro escrito a mano, porque cada instancia es un centro distinto. Recibe $b = brand().
--}}
<tr>
    <td style="padding: 22px 32px 18px; border-bottom: 2px solid {{ $b['color_primary'] }};">
        @if($b['logo_email_url'])
            <img src="{{ $b['logo_email_url'] }}" alt="{{ $b['clinic_name'] }}" style="height: 40px; display: block; margin-bottom: 8px;">
        @else
            <div style="font-size: 20px; font-weight: bold; color: {{ $b['color_primary'] }};">{{ $b['clinic_name'] }}</div>
        @endif
        @if($b['tagline'] !== '')
            <div style="font-size: 11px; color: #4b5563; text-transform: uppercase; letter-spacing: 1px;">{{ $b['tagline'] }}</div>
        @endif
    </td>
</tr>
