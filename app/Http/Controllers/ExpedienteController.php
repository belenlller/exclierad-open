<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ClinicalFile;
use App\Models\ClinicalNote;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientAntecedent;
use App\Models\PatientMerge;
use App\Services\SealVerifier;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Expediente clínico del paciente (multimodal):
 * resumen + antecedentes/alergias + notas NOM-004 versionadas + adjuntos de
 * laboratorio e imagen + historial de estudios. Todo acceso a PHI queda en
 * audit_log (append-only).
 */
class ExpedienteController extends Controller
{
    public function show(Request $request, int $id): Response|RedirectResponse
    {
        // Número de un alias (expediente unificado): se abre el expediente vigente y se avisa. El aviso
        // viaja en la URL (solo el número) y no como flash: otra petición en medio (p. ej. el
        // autoguardado de la nota al salir de la página) consumiría el flash antes de mostrarlo.
        $currentId = Patient::currentIdFor($id);
        if ($currentId !== $id && Patient::whereKey($id)->exists()) {
            return redirect()->route('expediente.show', ['id' => $currentId, 'alias' => $id]);
        }
        $aliasNumber = $request->integer('alias');
        $aliasNotice = $aliasNumber && $aliasNumber !== $id && Patient::currentIdFor($aliasNumber) === $id ? $aliasNumber : null;

        $patient = Patient::with([
            'allergies',
            'antecedents',
            'clinicalNotes' => fn ($q) => $q->where('is_current', true)
                ->with('author:id,name')->orderByDesc('created_at'),
            'clinicalFiles' => fn ($q) => $q->with('uploader:id,name')->orderByDesc('created_at'),
            'studies' => fn ($q) => $q->with(['branch:id,name', 'studyTypes:id,name'])
                ->orderByDesc('study_date'),
        ])->findOrFail($id);

        // Bitácora de acceso a PHI (NOM-004 / LFPDPPP).
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'EXPEDIENTE_VIEW',
            'patient_id' => $patient->id,
            'description' => "Consulta del expediente clínico del paciente #{$patient->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
        // Expediente compartido entre unidades: abrir un paciente de otra sede queda registrado aparte.
        \App\Support\CrossBranchAccess::record($request, $request->user(), $patient->id, 'expediente');

        return Inertia::render('Expediente', [
            'patient' => $patient,
            'noteTypes' => ClinicalNote::TYPES,
            // Tipos que se ofrecen al crear: el perfil de terminología quita los que no aplican (BM-06).
            'newNoteTypes' => array_diff_key(ClinicalNote::TYPES, array_flip(\App\Support\Terms::hiddenNoteTypes())),
            'antecedentTypes' => PatientAntecedent::TYPES,
            'fileKinds' => ClinicalFile::KINDS,
            'canWriteNotes' => Gate::allows('escribir-nota-clinica'),
            'successMessage' => session('success'),
            // Unificación de expedientes (feat/pacientes): historial y permiso del botón Unificar.
            'canMerge' => Gate::allows('unificar-pacientes'),
            'aliasNotice' => $aliasNotice,
            'merges' => $this->mergeHistory($patient),
            // Estado del sello de cada nota finalizada (íntegro, reasignado por unificación o alterado).
            'noteSeals' => app(SealVerifier::class)->verifyMany($patient->clinicalNotes->whereNotNull('finalized_at')),
            // Caja (feat/caja): estado de cuenta de la tarjeta de cliente frecuente.
            'loyalty' => \App\Domain\Loyalty\Services\LoyaltyService::enabled()
                ? app(\App\Domain\Loyalty\Services\LoyaltyService::class)->statementFor($patient)
                : null,
            // Etiqueta de cada estado del estudio (la pestaña Estudios mostraba el número).
            'statusLabels' => collect(\App\Enums\StudyStatus::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()]),
            // PACS: «Ver imágenes» por estudio y expediente radiológico (estudios ligados desde Orthanc).
            'pacs' => [
                'can_view' => Gate::allows('ver-imagenes'),
                'count' => Gate::allows('ver-imagenes') ? \App\Models\PacsStudy::uidsForPatient($patient->id)->count() : 0,
            ],
            // Hemodiálisis (solo con la bandera de instancia): sesiones del módulo y las registradas fuera de él.
            'hemodialysis' => \App\Support\Hemodialysis::enabled()
                ? app(\App\Domain\Hemodialysis\DialysisHistory::class)->forPatient($patient->id)
                : null,
        ]);
    }

    /**
     * Unificaciones en las que participa el expediente: los alias que absorbió (activas y
     * revertidas) y, si alguna vez fue alias de otro, esas también. Con lo movido y la cola PACS.
     */
    private function mergeHistory(Patient $patient): array
    {
        return PatientMerge::query()
            ->where('target_patient_id', $patient->id)
            ->orWhere('source_patient_id', $patient->id)
            ->with(['source:id,first_name,paternal_last_name,maternal_last_name', 'target:id,first_name,paternal_last_name,maternal_last_name',
                'mergedBy:id,name', 'revertedBy:id,name', 'pacsRelocations:id,patient_merge_id,study_id,study_instance_uid,direction,status'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (PatientMerge $m) => [
                'id' => $m->id,
                'role' => (int) $m->target_patient_id === (int) $patient->id ? 'target' : 'source',
                'source' => ['id' => $m->source_patient_id, 'full_name' => $m->source?->full_name],
                'target' => ['id' => $m->target_patient_id, 'full_name' => $m->target?->full_name],
                'source_snapshot' => $m->source_snapshot,
                'is_active' => (bool) $m->is_active,
                'reason' => $m->reason,
                'score' => $m->score,
                'match_reasons' => $m->match_reasons ?? [],
                'summary' => $m->summary ?? [],
                'merged_by' => $m->mergedBy?->name,
                'created_at' => $m->created_at?->toIso8601String(),
                'reverted_at' => $m->reverted_at?->toIso8601String(),
                'reverted_by' => $m->revertedBy?->name,
                'revert_reason' => $m->revert_reason,
                'pacs' => $m->pacsRelocations->map(fn ($r) => [
                    'study_id' => $r->study_id,
                    'uid' => $r->study_instance_uid,
                    'direction' => $r->direction,
                    'status' => $r->status,
                ])->values(),
            ])
            ->all();
    }

    // ── Alergias y antecedentes (los captura recepción o el médico) ──────────

    public function storeAllergy(Request $request, int $id)
    {
        $patient = Patient::findOrFail($id);
        $validated = $request->validate([
            'substance' => 'required|string|max:255',
            'severity' => 'nullable|string|max:50',
            'reaction' => 'nullable|string|max:255',
        ]);

        $patient->allergies()->create($validated);

        return redirect()->back()->with('success', 'Alergia registrada.');
    }

    public function destroyAllergy(int $id)
    {
        PatientAllergy::findOrFail($id)->delete();

        return redirect()->back()->with('success', 'Alergia eliminada.');
    }

    public function storeAntecedent(Request $request, int $id)
    {
        $patient = Patient::findOrFail($id);
        $validated = $request->validate([
            'type' => 'required|string|in:' . implode(',', array_keys(PatientAntecedent::TYPES)),
            'description' => 'required|string',
        ]);

        $patient->antecedents()->create($validated);

        return redirect()->back()->with('success', 'Antecedente registrado.');
    }

    public function destroyAntecedent(int $id)
    {
        PatientAntecedent::findOrFail($id)->delete();

        return redirect()->back()->with('success', 'Antecedente eliminado.');
    }

    // ── Notas clínicas NOM-004 (solo médicos/admin; gate en la ruta) ─────────

    public function storeNote(Request $request, int $id)
    {
        $patient = Patient::findOrFail($id);
        $validated = $request->validate([
            'type' => 'required|string|in:' . implode(',', array_keys(ClinicalNote::TYPES)),
            'content' => 'required|string',
            'study_id' => 'nullable|exists:studies,id',
            // Si viene note_id se trata de EDITAR esa nota (versiona si está finalizada).
            'note_id' => 'nullable|exists:clinical_notes,id',
        ]);

        DB::transaction(function () use ($patient, $validated, $request) {
            if (! empty($validated['note_id'])) {
                $existing = ClinicalNote::where('id', $validated['note_id'])
                    ->where('patient_id', $patient->id)
                    ->firstOrFail();

                if ($existing->finalized_at) {
                    // NOM-004: finalizada = inmutable → nueva versión en el mismo grupo.
                    $existing->update(['is_current' => null]);
                    $patient->clinicalNotes()->create([
                        'study_id' => $existing->study_id,
                        'user_id' => Auth::id(),
                        'type' => $existing->type,
                        'content' => $validated['content'],
                        'note_group' => $existing->note_group,
                        'is_current' => true,
                        'version' => $existing->version + 1,
                    ]);
                    $action = 'NOTE_NEW_VERSION';
                } else {
                    // Borrador: se edita en sitio.
                    $existing->update(['content' => $validated['content'], 'user_id' => Auth::id()]);
                    $action = 'NOTE_UPDATE_DRAFT';
                }
            } else {
                $patient->clinicalNotes()->create([
                    'study_id' => $validated['study_id'] ?? null,
                    'user_id' => Auth::id(),
                    'type' => $validated['type'],
                    'content' => $validated['content'],
                    'note_group' => (string) Str::uuid(),
                    'is_current' => true,
                    'version' => 1,
                ]);
                $action = 'NOTE_CREATE';
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => $action,
                'patient_id' => $patient->id,
                'description' => "Nota clínica ({$validated['type']}) del paciente #{$patient->id}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return redirect()->back()->with('success', 'Nota guardada.');
    }

    public function finalizeNote(Request $request, int $noteId)
    {
        $note = ClinicalNote::findOrFail($noteId);

        if ($note->finalized_at) {
            return redirect()->back()->withErrors(['error' => 'La nota ya está finalizada.']);
        }

        $note->update(['finalized_at' => Carbon::now(), 'approved_by' => Auth::id()]);

        // Sello criptográfico de la nota finalizada.
        // Llaves del payload: una sola fuente (SealVerifier::PAYLOAD_KEYS), la misma con que se verifica.
        app(\App\Services\DocumentSealService::class)->seal($note, app(\App\Services\SealVerifier::class)->payloadFor($note));

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'NOTE_FINALIZE',
            'patient_id' => $note->patient_id,
            'description' => "Nota clínica #{$note->id} finalizada (inmutable NOM-004)",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Nota finalizada: ahora es inmutable; correcciones crearán una nueva versión.');
    }

    // ── Adjuntos de laboratorio e imagen ─────────────────────────────────────

    public function storeFile(Request $request, int $id)
    {
        $patient = Patient::findOrFail($id);
        $validated = $request->validate([
            'kind' => 'required|string|in:' . implode(',', array_keys(ClinicalFile::KINDS)),
            'title' => 'required|string|max:255',
            'study_id' => 'nullable|exists:studies,id',
            // PDF/imagenes/DICOM; 25 MB máx.
            'file' => 'required|file|max:25600|mimes:pdf,jpg,jpeg,png,webp,dcm,dicom',
        ]);

        // Demo público: tope por archivo y cuota diaria por cuenta, IP e instalación; reserva de disco para todos.
        \App\Support\UploadQuota::assertFileSize($request->user(), 'archivo', (int) $request->file('file')->getSize());
        \App\Support\UploadQuota::consume($request->user(), \App\Support\UploadQuota::ARCHIVOS, (int) $request->file('file')->getSize());
        $disk = config('filesystems.uploads_disk');
        $path = $request->file('file')->store("expedientes/{$patient->id}", $disk);

        $file = $patient->clinicalFiles()->create([
            'study_id' => $validated['study_id'] ?? null,
            'uploaded_by' => Auth::id(),
            'kind' => $validated['kind'],
            'title' => $validated['title'],
            'file_path' => $path,
            'mime' => $request->file('file')->getClientMimeType(),
            'size' => $request->file('file')->getSize(),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CLINICAL_FILE_UPLOAD',
            'patient_id' => $patient->id,
            'description' => "Adjunto '{$file->title}' ({$file->kind}) subido al expediente #{$patient->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Archivo adjuntado al expediente.');
    }

    /** Descarga/visualización autenticada del adjunto, con bitácora de acceso PHI. */
    public function downloadFile(Request $request, int $fileId)
    {
        $file = ClinicalFile::findOrFail($fileId);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CLINICAL_FILE_VIEW',
            'patient_id' => $file->patient_id,
            'description' => "Adjunto '{$file->title}' consultado (expediente #{$file->patient_id})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $disk = $file->storageDisk();
        // DL-6: si el archivo ya no está en el almacenamiento, se avisa con un 404 legible (la ventana
        // se abre en otra pestaña), no con un archivo vacío ni un 500.
        if (! $disk->exists($file->file_path)) {
            return response(
                '<!doctype html><meta charset="utf-8"><title>Archivo no disponible</title>'
                .'<body style="font-family:system-ui,sans-serif;max-width:36rem;margin:4rem auto;padding:0 1rem;color:#334155">'
                .'<h1 style="font-size:1.25rem">Archivo no disponible</h1>'
                .'<p>El archivo no se encontró en el almacenamiento.'
                .' El registro se conserva en el expediente.</p></body>',
                404,
                ['Content-Type' => 'text/html; charset=UTF-8'],
            );
        }

        return response()->streamDownload(
            fn () => print($disk->get($file->file_path)),
            basename($file->file_path),
            ['Content-Type' => $file->mime ?? 'application/octet-stream'],
        );
    }
}
