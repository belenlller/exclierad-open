<?php

namespace App\Http\Controllers\Media;

use App\Domain\Media\NonDicom\Encapsulator;
use App\Domain\Media\NonDicom\NonDicomPublisher;
use App\Domain\Media\NonDicom\ObjectContext;
use App\Http\Controllers\Controller;
use App\Models\ClinicalFile;
use App\Models\Study;
use App\Support\ImagingScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/**
 * Objetos no DICOM al PACS (cédula 5) y el informe aprobado al PACS (cédula 52), de forma manual. La forma
 * por integración es `rad:no-dicom` (carpeta de entrada). Permiso de ruta: ver-imagenes; además, quien
 * envía un adjunto debe poder verlo donde vive (expediente u orden) y el informe, sus resultados.
 */
class NonDicomController extends Controller
{
    /** POST /medios/adjuntos/{clinicalFile}/pacs */
    public function clinicalFile(Request $request, ClinicalFile $clinicalFile, NonDicomPublisher $publisher): RedirectResponse|JsonResponse
    {
        $clinicalFile->loadMissing('study');
        $canSee = $clinicalFile->kind === ClinicalFile::KIND_SOLICITUD ? Gate::allows('ver-worklist') : Gate::allows('ver-expediente');
        abort_unless($canSee, 403);
        if ($clinicalFile->study) {
            abort_unless(ImagingScope::allowsStudy($request->user(), $clinicalFile->study), 403);
            // Mandar al PACS es escribir en el estudio: el acceso temporal solo deja ver (StudyPolicy::update).
            $this->authorize('update', $clinicalFile->study);
        }

        return $this->respond($request, fn () => $publisher->publishClinicalFile($clinicalFile, $request->user()->id));
    }

    /** POST /medios/estudios/{study}/informe-pacs: PDF del informe aprobado, encapsulado en el estudio. */
    public function report(Request $request, Study $study, NonDicomPublisher $publisher): RedirectResponse|JsonResponse
    {
        $this->authorize('viewResults', $study);
        $this->authorize('update', $study); // escritura en el PACS: el acceso temporal solo deja ver
        abort_unless(Gate::allows('consultar-interpretaciones') && ImagingScope::allowsStudy($request->user(), $study), 403);

        return $this->respond($request, fn () => $publisher->publishApprovedReport($study, $request->user()->id));
    }

    /** POST /medios/estudios/{study}/objeto: archivo suelto (PDF, imagen o video) al estudio. */
    public function upload(Request $request, Study $study, NonDicomPublisher $publisher): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $study); // escritura en el PACS: el acceso temporal solo deja ver
        abort_unless(ImagingScope::allowsStudy($request->user(), $study), 403);
        $v = $request->validate([
            'title' => ['required', 'string', 'max:64'],
            'file' => ['required', 'file', 'max:'.((int) config('medios.nondicom.max_mb', 512) * 1024),
                'mimetypes:application/pdf,image/jpeg,image/png,image/webp,image/gif,video/mp4,video/quicktime,video/x-msvideo,video/webm,video/mpeg'],
        ]);
        $file = $request->file('file');
        $mime = (string) $file->getMimeType();
        abort_if(Encapsulator::kindFor($mime) === null, 422, 'Tipo de archivo no admitido.');
        // Demo público: sin video (ffmpeg ocuparía un proceso de PHP-FPM minutos), tope por archivo y cuota diaria
        // por cuenta, IP e instalación; reserva de disco para todos (UploadQuota).
        abort_if(\App\Support\PublicDemo::appliesTo($request->user()) && str_starts_with($mime, 'video/')
            && ! config('demo.publico_limites.nodicom_video', false), 403, 'En el demo público no se convierten videos.');
        \App\Support\UploadQuota::assertFileSize($request->user(), 'no-dicom', (int) $file->getSize());
        \App\Support\UploadQuota::consume($request->user(), \App\Support\UploadQuota::ARCHIVOS, (int) $file->getSize());

        return $this->respond($request, fn () => $publisher->publishFile($file->getRealPath(), $mime, $v['title'],
            ObjectContext::forStudy($study), 'manual', $request->user()->id));
    }

    private function respond(Request $request, callable $action): RedirectResponse|JsonResponse
    {
        try {
            $row = $action();
        } catch (RuntimeException $e) {
            return $request->wantsJson()
                ? response()->json(['message' => $e->getMessage()], 422)
                : back()->with('error', $e->getMessage());
        }

        return $request->wantsJson()
            ? response()->json(['object' => ['id' => $row->id, 'sop_instance_uid' => $row->sop_instance_uid, 'study_instance_uid' => $row->study_instance_uid, 'status' => $row->status]], 201)
            : back()->with('success', 'Enviado al PACS como objeto DICOM.');
    }
}
