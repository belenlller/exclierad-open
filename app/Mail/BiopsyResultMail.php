<?php

namespace App\Mail;

use App\Models\BiopsyProcedure;
use App\Models\Study;
use App\Services\BiopsyResultPdfService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Biopsias: correo de entrega del RESULTADO DE BIOPSIA. Mismo mensaje y mismo enlace tokenizado al
 * portal que InterpretationResultMail (misma plantilla emails.interpretation-result); el adjunto es
 * la nota del procedimiento con el resultado y la correlación firmada (BiopsyResultPdfService).
 */
class BiopsyResultMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Study $study,
        public string $portalUrl,
    ) {}

    private function procedureName(): string
    {
        return $this->study->studyTypes->firstWhere('is_interventional', true)?->name ?? 'biopsia';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), brand('clinic_name')),
            subject: "Resultados de su {$this->procedureName()} · ".brand('clinic_name'),
        );
    }

    public function content(): Content
    {
        $patient = $this->study->patient;

        return new Content(
            view: 'emails.interpretation-result',
            with: [
                'patientName' => trim("{$patient->first_name} {$patient->paternal_last_name}"),
                'studyTypeName' => $this->procedureName(),
                'studyDate' => $this->study->biopsyProcedure?->performed_at ?? $this->study->study_date,
                'portalUrl' => $this->portalUrl,
            ],
        );
    }

    public function attachments(): array
    {
        $service = app(BiopsyResultPdfService::class);
        $pdf = $service->build($this->study);

        return [
            Attachment::fromData(fn () => $pdf->output(), $service->filename($this->study))
                ->withMime('application/pdf'),
        ];
    }
}
