<?php

namespace App\Http\Controllers\Media;

use App\Domain\Media\Import\MediaImporter;
use App\Domain\Media\PacsStoreClient;
use App\Http\Controllers\Controller;
use App\Models\MediaImport;
use App\Models\Patient;
use App\Support\UsageLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use RuntimeException;

/**
 * Carga de estudios previos desde CD/DVD u otro medio (cédula 6). Permiso: revisar-pacs (quien concilia con
 * el PACS) y ver-pacientes (elige el expediente). Cada importación es de quien la subió.
 */
class MediaImportController extends Controller
{
    public function index(Request $request, PacsStoreClient $store): InertiaResponse
    {
        $recent = MediaImport::with('patient:id,first_name,paternal_last_name,maternal_last_name')
            ->where('uploaded_by', $request->user()->id)->latest('id')->limit(20)->get()
            ->map(fn (MediaImport $i) => $this->present($i));

        return Inertia::render('Medios/Importar', [
            'imports' => $recent,
            'pacsWritable' => $store->configured(),
            'maxMb' => UsageLimits::for($request->user())->importMb,
        ]);
    }

    /**
     * POST /medios/importar: abre una importación. Cuota por persona (importaciones abiertas); los bytes se
     * cobran en cada parte (MediaImporter::appendChunk). Revisión de seguridad 2.0, B2.
     */
    public function store(Request $request): JsonResponse
    {
        $v = $request->validate(['label' => ['nullable', 'string', 'max:120']]);
        $limits = UsageLimits::for($request->user());
        if ($limits->importMb <= 0) {
            return response()->json(['message' => 'La importación de medios está apagada en este demo.'], 403);
        }
        $open = MediaImport::where('uploaded_by', $request->user()->id)->whereIn('status', MediaImport::OPEN)->count();
        if ($open >= $limits->importOpenPerUser) {
            return response()->json(['message' => "Tienes {$open} importación(es) sin terminar: envíala o descártala antes de abrir otra."], 429);
        }
        $import = MediaImport::create([
            'uuid' => (string) Str::uuid(),
            'uploaded_by' => $request->user()->id,
            'status' => MediaImport::UPLOADING,
            'source_label' => $v['label'] ?? null,
        ]);

        return response()->json(['import' => $this->present($import)], 201);
    }

    /** POST /medios/importar/{import}/parte: una parte de un archivo (append-only, en orden). */
    public function chunk(Request $request, MediaImport $mediaImport, MediaImporter $importer): JsonResponse
    {
        $this->own($request, $mediaImport);
        $v = $request->validate([
            'index' => ['required', 'integer', 'min:0'],
            'offset' => ['required', 'integer', 'min:0'],
            'path' => ['nullable', 'string', 'max:512'],
            'chunk' => ['required', 'file', 'max:16384'], // 16 MB por parte
        ]);
        try {
            $importer->appendChunk($mediaImport, (int) $v['index'], (string) ($v['path'] ?? ''), (int) $v['offset'], $request->file('chunk')->getRealPath());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'bytes' => $mediaImport->bytes]);
    }

    /** POST /medios/importar/{import}/analizar: valida con DCMTK y resume por estudio. */
    public function analyze(Request $request, MediaImport $mediaImport, MediaImporter $importer): JsonResponse
    {
        $this->own($request, $mediaImport);
        abort_unless($mediaImport->status === MediaImport::UPLOADING, 422, 'Esta importación ya se analizó.');
        try {
            $importer->analyze($mediaImport);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'import' => $this->present($mediaImport->fresh()),
            'suggestions' => $importer->suggestions($mediaImport),
        ]);
    }

    /** POST /medios/importar/{import}/enviar: concilia con el expediente y manda al PACS. */
    public function send(Request $request, MediaImport $mediaImport, MediaImporter $importer): JsonResponse
    {
        $this->own($request, $mediaImport);
        $v = $request->validate([
            'patient_id' => ['required', 'integer', 'exists:patients,id'],
            'uids' => ['required', 'array', 'min:1'],
            'uids.*' => ['required', 'string', 'max:64', 'regex:/^[0-9.]+$/'],
        ]);
        $patient = Patient::findOrFail(Patient::currentIdFor((int) $v['patient_id']));
        try {
            $importer->send($mediaImport, $patient, $v['uids'], $request->user()->id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['import' => $this->present($mediaImport->fresh('patient'))]);
    }

    public function discard(Request $request, MediaImport $mediaImport, MediaImporter $importer): JsonResponse
    {
        $this->own($request, $mediaImport);
        abort_if($mediaImport->status === MediaImport::SENT, 422, 'Ya se envió al PACS.');
        $importer->discard($mediaImport);

        return response()->json(['ok' => true]);
    }

    private function own(Request $request, MediaImport $import): void
    {
        abort_unless((int) $import->uploaded_by === (int) $request->user()->id, 404);
    }

    private function present(MediaImport $i): array
    {
        return [
            'id' => $i->id,
            'status' => $i->status,
            'label' => $i->source_label,
            'files' => $i->files_count,
            'mb' => round($i->bytes / 1048576, 1),
            'has_dicomdir' => $i->has_dicomdir,
            'invalid' => $i->invalid_count,
            'studies' => $i->summary ?? [],
            'patient' => $i->patient ? ['id' => $i->patient->id, 'full_name' => $i->patient->full_name] : null,
            'sent' => $i->sent_count,
            'failed' => $i->failed_count,
            'error' => $i->error,
            'created_at' => $i->created_at?->toIso8601String(),
        ];
    }
}
