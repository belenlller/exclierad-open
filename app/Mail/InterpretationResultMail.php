<?php

namespace App\Mail;

use App\Models\Interpretation;
use App\Services\InterpretationPdfService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/**
 * Correo de entrega de resultados al paciente:
 * mensaje en español con el PDF del reporte adjunto y el enlace tokenizado al portal.
 * Si el estudio tiene varios servicios, el PDF lleva todos los reportes APROBADOS del estudio.
 */
class InterpretationResultMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  string|null  $portalUrl  enlace tokenizado del PACIENTE (nunca va al médico)
     * @param  bool  $toDoctor  PA-08: copia al médico que envía, con la «carta al médico» y sin enlace
     */
    public function __construct(
        public Interpretation $interpretation,
        public ?string $portalUrl,
        public bool $toDoctor = false,
    ) {}

    public function envelope(): Envelope
    {
        $studyType = $this->servicesName() ?? 'estudio';

        return new Envelope(
            from: new Address((string) config('mail.from.address'), brand('clinic_name')),
            // Al médico: sin el nombre del paciente en el asunto (dato personal); va dentro del correo.
            subject: $this->toDoctor
                ? "Reporte de {$studyType} de su paciente · ".brand('clinic_name')
                : "Resultados de su {$studyType} · ".brand('clinic_name'),
        );
    }

    public function content(): Content
    {
        $patient = $this->interpretation->study->patient;

        if ($this->toDoctor) {
            return new Content(
                view: 'emails.interpretation-result-doctor',
                with: [
                    'doctorName' => (string) $this->interpretation->study->doctor?->name,
                    'patientName' => $patient->full_name,
                    'studyTypeName' => $this->servicesName() ?? 'Estudio clínico',
                    'studyDate' => $this->interpretation->study->study_date,
                ],
            );
        }

        return new Content(
            view: 'emails.interpretation-result',
            with: [
                'patientName' => trim("{$patient->first_name} {$patient->paternal_last_name}"),
                'studyTypeName' => $this->servicesName() ?? 'Estudio clínico',
                'studyDate' => $this->interpretation->study->study_date,
                'portalUrl' => $this->portalUrl,
            ],
        );
    }

    /**
     * Adjunta el PDF del reporte.
     */
    public function attachments(): array
    {
        $service = app(InterpretationPdfService::class);
        $pdf = $service->buildForStudy($this->interpretation->study, $this->reports(), $this->toDoctor);

        return [
            Attachment::fromData(fn () => $pdf->output(), $service->filename($this->interpretation))
                ->withMime('application/pdf'),
        ];
    }

    /** Reportes aprobados vigentes del estudio (al menos el que se envía). */
    private function reports(): Collection
    {
        $reports = app(InterpretationPdfService::class)->currentFor($this->interpretation->study, approvedOnly: true);

        return $reports->isEmpty() ? collect([$this->interpretation]) : $reports;
    }

    /** «Tórax PA y Abdomen superior»: los servicios que van en el PDF. */
    private function servicesName(): ?string
    {
        $names = $this->reports()->map(fn (Interpretation $i) => $i->studyType?->name)->filter()->unique()->values();

        return $names->isEmpty() ? null : $names->join(', ', ' y ');
    }
}
