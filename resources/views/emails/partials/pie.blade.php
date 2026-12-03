{{--
    Pie común de los correos: datos del centro (dirección, teléfonos, horario, web), aviso de privacidad
    con su URL y la leyenda de confidencialidad. Recibe $b = brand().
--}}
@php
    $contact = implode(' · ', array_filter([
        $b['address'],
        $b['contact_phone'] !== '' ? 'Tel. '.$b['contact_phone'] : '',
        $b['schedule'] !== '' ? 'Horario: '.$b['schedule'] : '',
        $b['website'],
    ]));
@endphp
<tr>
    <td style="padding: 14px 32px 16px; border-top: 1px solid #e5e7eb; font-size: 11px; line-height: 1.5; color: #6b7280;">
        <div style="font-weight: bold; color: #374151;">{{ $b['clinic_name'] }}@if($b['legal_name'] !== '') · {{ $b['legal_name'] }}@endif</div>
        @if($contact !== '')<div>{{ $contact }}</div>@endif
        @if($b['privacy_url'] !== '')
            <div style="margin-top: 6px;">{{ $b['privacy_notice'] }} <a href="{{ $b['privacy_url'] }}" style="color: #374151;">Aviso de privacidad</a>.</div>
        @endif
        <div style="margin-top: 6px; color: #9ca3af;">
            Este mensaje contiene información confidencial dirigida únicamente a su destinatario (LFPDPPP).
            Si lo recibió por error, elimínelo y notifique al remitente.
        </div>
    </td>
</tr>
