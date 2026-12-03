<?php

namespace App\Http\Controllers\Informes;

use App\Domain\Informes\Documents\PatientDocuments;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\PatientDocument;
use App\Models\Study;
use App\Models\User;
use App\Support\Informes\StudyScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Documentos del paciente y su visor (matriz 2, renglones 24, 61 y 62).
 *
 * Permisos (sin gates nuevos): ver y abrir, `consultar-interpretaciones`; subir, además `editar`
 * (fuera Dependencia, médico referente y capturista); enlazar al informe, `escribir-interpretacion`.
 * Siempre dentro del alcance del usuario: un documento de un estudio pide ver ese estudio
 * (StudyScope); uno solo del paciente, ver al menos un estudio de ese paciente. Abrir un documento
 * queda en la bitácora.
 */
class PatientDocumentController extends Controller
{
    public function index(Request $request, Patient $patient): JsonResponse
    {
        abort_unless(self::allowsPatient($request->user(), $patient), 404);
        $studyId = $request->integer('study_id') ?: null;
        $docs = PatientDocument::with('uploader:id,name')->where('patient_id', $patient->id)->latest('id')->limit(200)->get()
            ->filter(fn (PatientDocument $d) => self::allowsDocument($request->user(), $d))
            ->sortByDesc(fn (PatientDocument $d) => $studyId && (int) $d->study_id === $studyId ? 1 : 0)
            ->map->toPanel()->values();

        return response()->json(['documents' => $docs, 'formats' => PatientDocuments::FORMATS]);
    }

    public function store(Request $request, Patient $patient): JsonResponse
    {
        abort_unless(self::allowsPatient($request->user(), $patient), 404);
        $max = (int) config('informes.documentos.max_mb', 25) * 1024;
        $data = $request->validate([
            'file' => "required|file|max:{$max}",
            'title' => 'nullable|string|max:191',
            'study_id' => 'nullable|integer',
        ], ['file.max' => 'El documento pasa del tamaño permitido.']);
        $study = null;
        if (! empty($data['study_id'])) {
            $study = Study::where('patient_id', $patient->id)->find($data['study_id']);
            abort_unless($study && StudyScope::allows($request->user(), $study), 404);
        }
        // Reserva de disco y, en el demo público, tope por archivo (se lee entero al convertirlo) y cuota diaria.
        \App\Support\UploadQuota::assertFileSize($request->user(), 'documento', (int) $request->file('file')->getSize());
        \App\Support\UploadQuota::consume($request->user(), \App\Support\UploadQuota::ARCHIVOS, (int) $request->file('file')->getSize());
        $doc = PatientDocuments::store($patient, $study, $request->user(), $request->file('file'), $data['title'] ?? null);
        $this->audit($request, $doc, 'PATIENT_DOCUMENT_UPLOADED', "Documento «{$doc->title}» ({$doc->format}) agregado", ['sha256' => $doc->sha256]);

        return response()->json(['document' => $doc->load('uploader:id,name')->toPanel()], 201);
    }

    /** Vista segura del documento para el visor (HTML saneado o texto) con sus metadatos. */
    public function show(Request $request, PatientDocument $document): JsonResponse
    {
        abort_unless(self::allowsDocument($request->user(), $document), 404);
        $this->audit($request, $document, 'PATIENT_DOCUMENT_VIEWED', "Documento «{$document->title}» abierto en el visor", []);

        return response()->json(['document' => $document->load('uploader:id,name')->toPanel(), 'view' => PatientDocuments::render($document)]);
    }

    /** El original. PDF e imágenes se abren en línea; lo demás se descarga. Nunca se interpreta en el navegador. */
    public function file(Request $request, PatientDocument $document)
    {
        abort_unless(self::allowsDocument($request->user(), $document), 404);
        $bytes = $document->contents();
        abort_if($bytes === null, 404);
        $this->audit($request, $document, 'PATIENT_DOCUMENT_VIEWED', "Documento «{$document->title}» descargado", ['original' => true]);
        $inline = in_array($document->format, ['pdf', 'jpg', 'png'], true);
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $document->title).'.'.($document->format === 'cda' ? 'xml' : $document->format);

        return response($bytes, 200, self::safeHeaders($inline ? $document->mime : 'application/octet-stream', $inline, $name));
    }

    /** PDF anexo de un CDA. */
    public function attachment(Request $request, PatientDocument $document)
    {
        abort_unless(self::allowsDocument($request->user(), $document), 404);
        $bytes = $document->attachmentContents();
        abort_if($bytes === null, 404);
        $this->audit($request, $document, 'PATIENT_DOCUMENT_VIEWED', "PDF anexo del CDA «{$document->title}» abierto", ['attachment' => true]);

        return response($bytes, 200, self::safeHeaders('application/pdf', true, 'anexo.pdf'));
    }

    /** Enlaza (o desenlaza) el documento de un estudio con su informe (renglón 24). */
    public function link(Request $request, PatientDocument $document): JsonResponse
    {
        abort_unless(self::allowsDocument($request->user(), $document), 404);
        $linked = (bool) $request->validate(['linked' => 'required|boolean'])['linked'];
        if (! $document->study_id) {
            return response()->json(['message' => 'Solo se enlaza al informe un documento asociado a un estudio.'], 422);
        }
        $document->update(['linked_to_report' => $linked]);
        $this->audit($request, $document, 'PATIENT_DOCUMENT_LINKED', ($linked ? 'Enlazado' : 'Desenlazado')." al informe: «{$document->title}»", ['linked' => $linked]);

        return response()->json(['document' => $document->load('uploader:id,name')->toPanel()]);
    }

    public static function allowsPatient(User $user, Patient $patient): bool
    {
        return StudyScope::apply(Study::where('patient_id', $patient->id), $user)->exists();
    }

    public static function allowsDocument(User $user, PatientDocument $document): bool
    {
        if ($document->study_id) {
            return $document->study && StudyScope::allows($user, $document->study);
        }

        return $document->patient && self::allowsPatient($user, $document->patient);
    }

    private static function safeHeaders(string $mime, bool $inline, string $name): array
    {
        return [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            // Aunque el navegador lo abra, no ejecuta scripts ni formularios ni toma el origen de la app. El PDF va sin
            // «sandbox» porque Chrome no pinta un PDF en un documento aislado; su visor no ejecuta scripts de la página.
            'Content-Security-Policy' => $mime === 'application/pdf' ? "default-src 'none'; object-src 'self'" : "sandbox; default-src 'none'; img-src 'self' data:",
            'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
        ];
    }

    private function audit(Request $request, PatientDocument $doc, string $action, string $description, array $values): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => $action, 'description' => $description,
            'patient_id' => $doc->patient_id, 'study_id' => $doc->study_id,
            'model_type' => PatientDocument::class, 'model_id' => $doc->id,
            'new_values' => $values ?: null,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);
    }
}
