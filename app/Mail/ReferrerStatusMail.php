<?php

namespace App\Mail;

use App\Models\Doctor;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\URL;

/**
 * Resumen de estatus para el médico remitente (matriz 2, renglón 33): folio, fecha, servicio,
 * estatus e iniciales del paciente; sin informe, sin diagnósticos y con enlace de baja.
 */
class ReferrerStatusMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $unsubscribeUrl;

    /** @param  list<array>  $rows */
    public function __construct(public Doctor $doctor, public array $rows, public string $subjectLine, public string $intro)
    {
        $this->unsubscribeUrl = URL::temporarySignedRoute('referrer.unsubscribe', now()->addDays(180), ['doctor' => $doctor->id]);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), brand('clinic_name')),
            subject: $this->subjectLine.' · '.brand('clinic_name'),
        );
    }

    public function headers(): Headers
    {
        return new Headers(text: ['List-Unsubscribe' => '<'.$this->unsubscribeUrl.'>']);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.referrer-status', with: [
            'doctorName' => (string) $this->doctor->name,
            'intro' => $this->intro,
            'rows' => $this->rows,
            'unsubscribeUrl' => $this->unsubscribeUrl,
        ]);
    }
}
