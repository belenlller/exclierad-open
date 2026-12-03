<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ClinicalFile;
use App\Models\Study;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Adjuntos de la ORDEN DE SOLICITUD del estudio (tab Solicitud de la Lista de Trabajo): la orden
 * médica, el pase de la aseguradora o el envío de otro médico con el que llega el paciente.
 *
 * Reusa los adjuntos del expediente (`clinical_files`, mismo disco `filesystems.uploads_disk`) con
 * `kind = solicitud`: la orden queda en el EXPEDIENTE del paciente, no colgada de una pantalla.
 * Alta, consulta y baja dejan audit_log (acceso a PHI). La baja borra el archivo; la bitácora queda.
 */
class StudyRequestFileController extends Controller
{
    /** Subir una orden de solicitud (PDF o imagen, ≤ 25 MB). */
    public function store(Request $request, Study $study)
    {
        $this->ensureFileBranch($request->user(), $study->branch_id);

        $validated = $request->validate([
            'title' => 'nullable|string|max:255',
            'file' => 'required|file|max:25600|mimes:pdf,jpg,jpeg,png,webp',
        ]);

        $file = $request->file('file');
        // Demo público: tope por archivo y cuota diaria por cuenta, IP e instalación; reserva de disco para todos.
        \App\Support\UploadQuota::assertFileSize($request->user(), 'archivo', (int) $file->getSize());
        \App\Support\UploadQuota::consume($request->user(), \App\Support\UploadQuota::ARCHIVOS, (int) $file->getSize());
        $path = $file->store("expedientes/{$study->patient_id}/solicitudes", config('filesystems.uploads_disk'));

        $record = ClinicalFile::create([
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'uploaded_by' => Auth::id(),
            'kind' => ClinicalFile::KIND_SOLICITUD,
            'title' => ($validated['title'] ?? null) ?: $file->getClientOriginalName(),
            'file_path' => $path,
            'mime' => $file->getClientMimeType(),
            'size' => $file->getSize(),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'STUDY_REQUEST_FILE_UPLOAD',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Orden de solicitud '{$record->title}' adjuntada al estudio #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Orden de solicitud adjuntada.');
    }

    /** Descarga/visualización autenticada, con bitácora de acceso a PHI. */
    public function download(Request $request, ClinicalFile $clinicalFile)
    {
        abort_unless($clinicalFile->kind === ClinicalFile::KIND_SOLICITUD, 404);
        $this->ensureFileBranch($request->user(), $clinicalFile->study?->branch_id);

        $disk = $clinicalFile->storageDisk();
        abort_unless($disk->exists($clinicalFile->file_path), 404);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'STUDY_REQUEST_FILE_VIEW',
            'patient_id' => $clinicalFile->patient_id,
            'study_id' => $clinicalFile->study_id,
            'description' => "Orden de solicitud '{$clinicalFile->title}' consultada (estudio #{$clinicalFile->study_id})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->streamDownload(
            fn () => print ($disk->get($clinicalFile->file_path)),
            basename($clinicalFile->file_path),
            ['Content-Type' => $clinicalFile->mime ?? 'application/octet-stream'],
        );
    }

    /** Baja del adjunto (ruta bajo `can:eliminar`). El archivo se borra; la bitácora se queda. */
    public function destroy(Request $request, ClinicalFile $clinicalFile)
    {
        abort_unless($clinicalFile->kind === ClinicalFile::KIND_SOLICITUD, 404);
        $this->ensureFileBranch($request->user(), $clinicalFile->study?->branch_id);

        $clinicalFile->storageDisk()->delete($clinicalFile->file_path);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'STUDY_REQUEST_FILE_DELETE',
            'patient_id' => $clinicalFile->patient_id,
            'study_id' => $clinicalFile->study_id,
            'description' => "Orden de solicitud '{$clinicalFile->title}' eliminada del estudio #{$clinicalFile->study_id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $clinicalFile->delete();

        return redirect()->back()->with('success', 'Orden de solicitud eliminada.');
    }

    /** El adjunto vive bajo la unidad de su estudio: mismo alcance que la lista de trabajo. */
    private function ensureFileBranch(User $user, ?int $branchId): void
    {
        $scoped = $user->scopedBranch();
        abort_unless($scoped === null || $branchId === null || $scoped === (int) $branchId, 403, 'El estudio pertenece a otra unidad.');
    }
}
