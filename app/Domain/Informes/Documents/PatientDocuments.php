<?php

namespace App\Domain\Informes\Documents;

use App\Models\Patient;
use App\Models\PatientDocument;
use App\Models\Study;
use App\Models\User;
use App\Support\ReportHtml;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

/**
 * Documentos del paciente (matriz 2, renglones 24, 61 y 62): alta y visor seguro.
 *
 * - El formato se decide por el contenido, no solo por la extensión: PDF por su firma %PDF, JPG y PNG
 *   por sus bytes mágicos, DOC por la firma OLE, RTF por {\rtf, CDA por su raíz ClinicalDocument en
 *   urn:hl7-org:v3; lo demás de texto, por la extensión (HTML, XML o TXT) si es UTF-8 válido.
 * - El original se guarda sin tocar. El visor nunca entrega HTML crudo: HTML, CDA, DOC y RTF salen
 *   saneados con la lista blanca de ReportHtml; XML y TXT, como texto; PDF e imágenes, con su tipo
 *   exacto, `nosniff` y una CSP `sandbox`.
 * - DOC y RTF se convierten a HTML en el servidor con `textutil` (nativo de macOS). Sin la
 *   herramienta, el visor lo dice y ofrece la descarga.
 */
final class PatientDocuments
{
    public const FORMATS = [
        'cda' => 'HL7 CDA', 'pdf' => 'PDF', 'jpg' => 'JPG', 'png' => 'PNG', 'html' => 'HTML',
        'xml' => 'XML', 'txt' => 'Texto', 'doc' => 'Word (DOC)', 'rtf' => 'RTF',
    ];

    private const MIME = [
        'cda' => 'text/xml', 'pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png', 'html' => 'text/html',
        'xml' => 'text/xml', 'txt' => 'text/plain', 'doc' => 'application/msword', 'rtf' => 'application/rtf',
    ];

    public static function store(Patient $patient, ?Study $study, User $user, UploadedFile $file, ?string $title): PatientDocument
    {
        $bytes = (string) file_get_contents($file->getRealPath());
        $format = self::detect($bytes, strtolower($file->getClientOriginalExtension()));
        if ($format === null) {
            throw ValidationException::withMessages(['file' => 'Formato no admitido: CDA, PDF, JPG, PNG, HTML, XML, TXT, DOC o RTF.']);
        }

        $cda = $format === 'cda' ? CdaReader::parse($bytes) : null;
        $disk = config('filesystems.uploads_disk', 'local');
        $base = sprintf('documentos/%d/%s', $patient->id, Str::uuid());
        Storage::disk($disk)->put("{$base}.{$format}", $bytes);
        $attachment = null;
        if ($cda && ($pdf = $cda->pdfAttachment())) {
            $attachment = "{$base}-anexo.pdf";
            Storage::disk($disk)->put($attachment, $pdf);
        }
        $header = $cda?->header() ?? [];
        $name = mb_substr(trim(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)), 0, 191);

        return PatientDocument::create([
            'patient_id' => $patient->id, 'study_id' => $study?->id, 'uploaded_by' => $user->id,
            'title' => mb_substr(trim((string) $title) ?: ($header['title'] ?? '') ?: $name ?: 'Documento', 0, 191),
            'format' => $format, 'mime' => self::MIME[$format], 'disk' => $disk, 'path' => "{$base}.{$format}",
            'size_bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 191),
            'attachment_path' => $attachment,
            'source_patient_info' => $cda ? $cda->sourcePatientInfo() : self::sourcePatientInfoFor($patient),
            'cda_header' => $cda ? $header : null,
            'document_date' => isset($header['effective_time']) ? \Carbon\Carbon::createFromFormat('Ymd', $header['effective_time'])->toDateString() : null,
        ]);
    }

    /** Formato por contenido; null si no se admite. */
    public static function detect(string $bytes, string $ext): ?string
    {
        if (str_starts_with($bytes, '%PDF')) {
            return 'pdf';
        }
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'jpg';
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            return 'png';
        }
        if (str_starts_with($bytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            return $ext === 'doc' ? 'doc' : null;
        }
        if (str_starts_with(ltrim($bytes), '{\rtf')) {
            return 'rtf';
        }
        // Texto (XML, HTML, TXT): UTF-8 válido y sin bytes nulos; un TXT en otra codificación se convierte al verlo.
        if (str_contains($bytes, "\0") || (! mb_check_encoding($bytes, 'UTF-8') && $ext !== 'txt')) {
            return null;
        }
        if (in_array($ext, ['xml', 'cda'], true) || str_starts_with(ltrim($bytes, "\xEF\xBB\xBF \t\r\n"), '<?xml')) {
            return CdaReader::parse($bytes) ? 'cda' : (CdaReader::load($bytes) ? 'xml' : null);
        }
        if (in_array($ext, ['html', 'htm'], true)) {
            return 'html';
        }
        if ($ext === 'txt') {
            return 'txt';
        }

        return null;
    }

    /** sourcePatientInfo con los datos del sistema cuando el documento no trae los suyos. */
    public static function sourcePatientInfoFor(Patient $patient): array
    {
        $authority = (string) (config('informes.documentos.assigning_authority') ?: brand('clinic_name', 'RIS'));
        $sex = match (mb_strtoupper(trim((string) $patient->gender))) { 'M', 'H', 'MASCULINO', 'HOMBRE' => 'M', 'F', 'FEMENINO', 'MUJER' => 'F', default => 'U' };

        return array_filter([
            'PID-3' => Patient::currentIdFor((int) $patient->id).'^^^'.$authority,
            'PID-5' => trim(trim("{$patient->paternal_last_name} {$patient->maternal_last_name}").'^'.$patient->first_name, '^'),
            'PID-7' => $patient->birth_date?->format('Ymd') ?? '',
            'PID-8' => $sex,
            'PID-11' => trim((string) $patient->address) !== '' ? trim($patient->address).'^^'.trim((string) $patient->municipality).'^'.trim((string) $patient->state) : '',
        ], fn ($v) => $v !== '');
    }

    /**
     * Lo que pinta el visor: {kind: html|text|file|unavailable, html?, text?, attachment?, warning?}.
     * El HTML siempre pasa por la lista blanca.
     */
    public static function render(PatientDocument $document): array
    {
        // HTML, DOC y RTF: el HTML ya saneado se guarda junto al original la primera vez y las vistas siguientes lo
        // leen. Convertir con `textutil` cuesta segundos de CPU y cientos de MB por vista, y sanear un HTML grande
        // también (segunda revisión de seguridad 2.0, S8).
        if (in_array($document->format, ['html', 'doc', 'rtf'], true) && ($cached = self::cachedView($document)) !== null) {
            return ['kind' => 'html', 'html' => $cached];
        }
        $bytes = $document->contents();
        if ($bytes === null) {
            return ['kind' => 'unavailable', 'message' => 'El archivo no está en el almacenamiento.'];
        }

        return match ($document->format) {
            'pdf', 'jpg', 'png' => ['kind' => 'file'],
            'html' => self::remember($document, ['kind' => 'html', 'html' => ReportHtml::sanitize($bytes)]),
            'txt' => ['kind' => 'text', 'text' => mb_check_encoding($bytes, 'UTF-8') ? $bytes : mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252')],
            'xml' => ['kind' => 'text', 'text' => self::prettyXml($bytes)],
            'cda' => self::renderCda($document, $bytes),
            'doc', 'rtf' => self::renderConverted($document, $bytes),
            default => ['kind' => 'unavailable', 'message' => 'Formato sin visor.'],
        };
    }

    private static function renderCda(PatientDocument $document, string $bytes): array
    {
        $cda = CdaReader::parse($bytes);
        $html = $cda ? ReportHtml::sanitize($cda->narrativeHtml()) : '';

        return [
            'kind' => $html !== '' ? 'html' : ($document->attachment_path ? 'attachment' : 'text'),
            'html' => $html,
            'text' => $html === '' && ! $document->attachment_path ? self::prettyXml($bytes) : null,
            'attachment' => (bool) $document->attachment_path,
        ];
    }

    /** Vista ya saneada guardada junto al original, o null. */
    private static function cachedView(PatientDocument $document): ?string
    {
        $disk = Storage::disk($document->disk);
        $path = self::viewPath($document);

        return $disk->exists($path) && $disk->exists($document->path) ? (string) $disk->get($path) : null;
    }

    /** Guarda el HTML saneado de una vista lograda y la devuelve igual. */
    private static function remember(PatientDocument $document, array $view): array
    {
        if (($view['kind'] ?? null) === 'html' && is_string($view['html'] ?? null)) {
            try {
                Storage::disk($document->disk)->put(self::viewPath($document), $view['html']);
            } catch (\Throwable) {
                // Sin la copia, la siguiente vista vuelve a convertir; no se rompe la de ahora.
            }
        }

        return $view;
    }

    /** Ruta de la vista saneada: junto al original, con su propio sufijo (la limpieza del demo la borra con él). */
    public static function viewPath(PatientDocument $document): string
    {
        return $document->path.'.vista.html';
    }

    private static function renderConverted(PatientDocument $document, string $bytes): array
    {
        $bin = (string) config('informes.documentos.textutil');
        if ($bin === '' || ! is_executable($bin)) {
            return ['kind' => 'unavailable', 'message' => 'Este servidor no tiene la herramienta para convertir DOC o RTF; descarga el original.'];
        }
        // Una conversión a la vez en toda la instalación: cada `textutil` toma segundos de CPU y cientos de MB.
        $lock = \Illuminate\Support\Facades\Cache::lock('documentos:textutil', (int) config('informes.documentos.convert_timeout', 20) + 10);
        if (! $lock->get()) {
            return ['kind' => 'unavailable', 'message' => 'El servidor está convirtiendo otro documento; intenta de nuevo en unos segundos.'];
        }
        try {
            return self::remember($document, self::convertWithTextutil($document, $bytes, $bin));
        } finally {
            $lock->release();
        }
    }

    private static function convertWithTextutil(PatientDocument $document, string $bytes, string $bin): array
    {
        $dir = sys_get_temp_dir().'/doc-'.Str::uuid();
        mkdir($dir, 0700);
        $in = "{$dir}/original.{$document->format}";
        file_put_contents($in, $bytes);
        try {
            $process = new Process([$bin, '-convert', 'html', '-stdout', '-noload', '-nostore', '-strip', $in], $dir, ['HOME' => $dir]);
            $process->setTimeout((int) config('informes.documentos.convert_timeout', 20));
            $process->run();
            if (! $process->isSuccessful() || trim($process->getOutput()) === '') {
                return ['kind' => 'unavailable', 'message' => 'No se pudo convertir el documento; descarga el original.'];
            }

            return ['kind' => 'html', 'html' => ReportHtml::sanitize($process->getOutput())];
        } catch (\Throwable) {
            return ['kind' => 'unavailable', 'message' => 'No se pudo convertir el documento; descarga el original.'];
        } finally {
            @unlink($in);
            @rmdir($dir);
        }
    }

    private static function prettyXml(string $bytes): string
    {
        $doc = CdaReader::load($bytes);
        if (! $doc) {
            return mb_check_encoding($bytes, 'UTF-8') ? $bytes : '';
        }
        $doc->formatOutput = true;
        $doc->preserveWhiteSpace = false;

        return (string) $doc->saveXML();
    }
}
