<?php

namespace App\Services;

use App\Enums\StudyStatus;
use App\Models\DocumentSeal;
use App\Models\Interpretation;
use App\Models\ResultToken;
use App\Models\Study;
use App\Support\Impresos\Pdf;
use App\Support\Impresos\PrintBrand;
use App\Support\Impresos\Qr;
use App\Support\ReportHtml;
use Barryvdh\DomPDF\PDF as PdfDocument;
use Illuminate\Support\Collection;

/**
 * Genera el PDF de resultados: membrete del centro, datos del paciente/estudio, el reporte de
 * cada servicio con la firma y cédula de quien lo aprobó, y QR de acceso al portal de resultados.
 *
 * Un estudio con varios servicios lleva una interpretación por servicio: hay PDF por servicio
 * (build) y uno combinado del estudio (buildForStudy), con un apartado y una firma por servicio.
 *
 * NOM-004: el PDF SIEMPRE se construye desde la versión vigente (is_current) de cada
 * interpretación; nunca se edita una interpretación para generarlo. Un reporte con marcado HTML
 * se imprime saneado (ReportHtml).
 *
 * Formato: carta vertical; membrete de
 * página completa desde brand(); lugar y fecha; ficha del paciente en el encabezado de CADA hoja;
 * firma con especialidad y las dos cédulas del médico; pie con contacto, licencia sanitaria,
 * responsable sanitario, aviso de privacidad y QR al portal (ResultToken, nunca usuario/contraseña).
 * Variante «carta al médico» ($toDoctor): «Dr(a). … Presente.-» al inicio de cada servicio.
 */
class InterpretationPdfService
{
    /**
     * PDF de un servicio: la versión vigente de esa interpretación.
     */
    public function build(Interpretation $interpretation, bool $toDoctor = false, ?ResultToken $qrToken = null): PdfDocument
    {
        $current = $this->currentVersionOf($interpretation);

        return $this->buildForStudy($current->study, collect([$current]), $toDoctor, $qrToken);
    }

    /**
     * PDF combinado del estudio: un apartado por interpretación, en el orden recibido.
     *
     * @param  Collection<int, Interpretation>  $interpretations
     */
    public function buildForStudy(Study $study, Collection $interpretations, bool $toDoctor = false, ?ResultToken $qrToken = null): PdfDocument
    {
        // Impresos v2: carta vertical con «Página X de Y» estampado en cada hoja.
        return Pdf::fromHtml($this->html($study, $interpretations, $toDoctor, $qrToken));
    }

    /**
     * Interpretaciones oficiales vigentes del estudio, en el orden de sus servicios. Con
     * $approvedOnly solo las aprobadas (lo único que se entrega al paciente).
     *
     * @return Collection<int, Interpretation>
     */
    public function currentFor(Study $study, bool $approvedOnly = false): Collection
    {
        $current = Interpretation::where('study_id', $study->id)
            ->where('kind', '!=', 'practica')
            ->where('is_current', true)
            ->when($approvedOnly, fn ($q) => $q->where('status', StudyStatus::APROBADO->value))
            ->get();

        $order = $study->studyTypes()->pluck('study_types.id')->flip();

        return $current->sortBy(fn (Interpretation $i) => [$order[$i->study_type_id] ?? PHP_INT_MAX, $i->study_type_id])
            ->values();
    }

    /**
     * HTML que recibe dompdf (separado de build para poder probar el contenido impreso).
     *
     * @param  Collection<int, Interpretation>  $interpretations
     */
    public function html(Study $study, Collection $interpretations, bool $toDoctor = false, ?ResultToken $qrToken = null): string
    {
        $study->loadMissing(['patient', 'doctor', 'branch', 'technician', 'equipment']);

        // QR → URL pública tokenizada del portal (mecanismo result_tokens, 72h). Cada PDF lleva un token
        // nuevo (en la base solo vive su hash); el portal pasa uno ya acotado a su propia sesión.
        // Nunca usuario y contraseña impresos: solo el enlace opaco con su segundo factor.
        // Sin portal de resultados en la unidad del estudio, el PDF sale sin QR ni enlace.
        $token = $qrToken ?? ($study->portalEnabled() ? ResultToken::issueFor($study, ResultToken::DEFAULT_TTL_HOURS, ResultToken::CHANNEL_PDF) : null);
        $portalUrl = $token?->url();

        $reports = $interpretations->map(function (Interpretation $interpretation) {
            $interpretation->loadMissing(['user', 'studyType', 'reviewer', 'approver']);

            // Firma/cédula: del APROBADOR cuando existe (separación autor/validador);
            // fallback al autor (comportamiento previo) si approved_by es null.
            $signer = $interpretation->approver ?? $interpretation->user;
            // Firma digitalizada: disco privado (MF-01) o, si es de antes, el público.
            // Como data URI: dompdf no lee archivos fuera de la raíz de la app (storage compartido o por centro).
            $signaturePath = \App\Support\UserSignature::dataUri($signer);

            return [
                'interpretation' => $interpretation,
                // Matriz 2, renglón 60: las imágenes clave del informe viajan como data URI, solo las del estudio.
                'body' => \App\Support\Informes\ReportImages::resolve(ReportHtml::render($interpretation->text),
                    \App\Domain\Informes\ReportGroups::studyIdsForInterpretation($interpretation), [\App\Support\Informes\ReportImages::class, 'dataUri']),
                // Matriz 2, renglones 14 y 25: con qué otros servicios se informó en conjunto.
                'combinedWith' => \App\Domain\Informes\ReportGroups::printLines($interpretation),
                'isHtml' => ReportHtml::isHtml($interpretation->text),
                'radiologist' => $signer, // Médico responsable que firma (aprobador o autor)
                'signaturePath' => $signaturePath,
                // Folio de integridad: hash del sello criptográfico (si el documento fue sellado).
                'sealHash' => DocumentSeal::where('sealable_type', Interpretation::class)
                    ->where('sealable_id', $interpretation->id)->latest('id')->value('seal_hash'),
                // Matriz 2, renglón 60: firmas de elaboración y revisión cuando el servicio pide más de una.
                'signatures' => \App\Domain\Informes\SigningProfile::state($interpretation->loadMissing('practiceSource.user')),
            ];
        })->values();

        // Fecha de expedición: la aprobación más reciente; sin aprobar (borrador), hoy.
        $issuedAt = $interpretations->pluck('approved_at')->filter()->max() ?? now();

        return view('interpretation-pdf', [
            'study' => $study,
            'patient' => $study->patient,
            'doctor' => $study->doctor,           // Médico tratante (que envía)
            'technician' => $study->technician,   // Quien realizó el estudio
            'reports' => $reports,
            // Servicios de ESTE documento, para el encabezado repetido en cada hoja.
            'servicesLabel' => $interpretations->map(fn (Interpretation $i) => $i->studyType?->name)->filter()->unique()->join(' · '),
            'issuedAt' => $issuedAt,
            'toDoctor' => $toDoctor,
            'qrDataUri' => $portalUrl ? Qr::dataUri($portalUrl) : null,
            'portalUrl' => $portalUrl,
            'tokenExpiresAt' => $token?->expires_at,
            // Membrete y datos sanitarios de la SEDE donde se hizo el estudio (solo la Matriz hereda los de la marca, BX-17).
            'doc' => PrintBrand::for($study->branch),
            'emitidoAt' => now(),
            // Matriz 2, renglón 69: título, letra, rótulos, autoría y nota final editables.
            'format' => \App\Support\Informes\ReportFormat::get(),
            // Matriz 2, renglón 24: documentos digitalizados del estudio enlazados al informe.
            'linkedDocuments' => self::linkedDocumentLines($study),
        ])->render();
    }

    /** Documentos del estudio enlazados al informe, como renglones «título (formato, fecha)». @return list<string> */
    public static function linkedDocumentLines(Study $study): array
    {
        return \App\Models\PatientDocument::where('study_id', $study->id)->where('linked_to_report', true)->orderBy('id')->get()
            ->map(fn ($d) => $d->title.' ('.(\App\Domain\Informes\Documents\PatientDocuments::FORMATS[$d->format] ?? $d->format)
                .($d->document_date ? ', '.$d->document_date->format('d/m/Y') : '').')')->all();
    }

    /**
     * Nombre de archivo: "YYYY-MM-DD Apellidos Nombre.pdf".
     */
    public function filename(Interpretation $interpretation): string
    {
        return $this->filenameForStudy($interpretation->study);
    }

    public function filenameForStudy(Study $study): string
    {
        $patient = $study->patient;
        $name = trim("{$patient->paternal_last_name} {$patient->maternal_last_name} {$patient->first_name}");
        $date = $study->study_date?->format('Y-m-d') ?? now()->format('Y-m-d');

        return "{$date} {$name}.pdf";
    }

    /**
     * NOM-004: si piden una versión histórica, se resuelve a la versión vigente del mismo
     * (estudio, tipo de estudio). El PDF refleja el reporte oficial actual.
     */
    private function currentVersionOf(Interpretation $interpretation): Interpretation
    {
        if ($interpretation->is_current) {
            return $interpretation;
        }

        return Interpretation::where('study_id', $interpretation->study_id)
            ->where('study_type_id', $interpretation->study_type_id)
            ->where('is_current', true)
            ->first() ?? $interpretation;
    }
}
