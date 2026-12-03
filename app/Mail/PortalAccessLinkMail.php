<?php

namespace App\Mail;

use App\Models\Patient;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Magic-link de autoservicio del portal de resultados (C-1): el paciente solicitó
 * un enlace nuevo con su correo registrado. Solo lleva el enlace tokenizado y su
 * vigencia real; NO adjunta PHI (el reporte se consulta ya dentro del portal).
 */
class PortalAccessLinkMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Patient $patient,
        public string $portalUrl,
        public CarbonInterface $expiresAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), brand('clinic_name')),
            subject: 'Su enlace de acceso a resultados · '.brand('clinic_name'),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.portal-access-link',
            with: [
                'patientName' => trim("{$this->patient->first_name} {$this->patient->paternal_last_name}"),
                'portalUrl' => $this->portalUrl,
                'expiresAt' => $this->expiresAt,
            ],
        );
    }
}
