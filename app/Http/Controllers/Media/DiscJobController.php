<?php

namespace App\Http\Controllers\Media;

use App\Domain\Media\Disc\DiscJobProcessor;
use App\Domain\Media\PacsStoreClient;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\DiscJob;
use App\Models\PacsStudy;
use App\Models\Patient;
use App\Models\Study;
use App\Models\User;
use App\Support\DiskSpace;
use App\Support\ImagingScope;
use App\Support\UsageLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Grabado de discos DICOM desde cualquier estación con navegador (cédula 47-53). Permiso: ver-imagenes, y
 * por sede (ImagingScope): solo se graban y se ven los trabajos de imágenes que el usuario puede ver.
 */
class DiscJobController extends Controller
{
    /** GET /medios/discos: cola de discos y estado. */
    public function index(Request $request, PacsStoreClient $store): InertiaResponse
    {
        $user = $request->user();
        $jobs = DiscJob::with(['patient:id,first_name,paternal_last_name,maternal_last_name', 'requester:id,name'])
            ->latest('id')->limit(100)->get()
            ->filter(fn (DiscJob $j) => $this->allows($user, $j))
            ->take(50)->values()->map(fn (DiscJob $j) => $this->present($j));

        return Inertia::render('Medios/Discos', [
            'jobs' => $jobs,
            'publisher' => (string) config('medios.disc.publisher'),
            'canImport' => Gate::allows('revisar-pacs') && Gate::allows('ver-pacientes'),
            'pacsWritable' => $store->configured(),
        ]);
    }

    /**
     * POST /medios/discos: uno o varios estudios del PACS de un paciente, con sus informes aprobados.
     * El disco se arma después de responder; la pantalla consulta el estado.
     */
    public function store(Request $request, DiscJobProcessor $processor): RedirectResponse|JsonResponse
    {
        $v = $request->validate([
            'patient_id' => ['required', 'integer', 'exists:patients,id'],
            'uids' => ['required', 'array', 'min:1', 'max:'.(int) config('medios.disc.max_studies', 10)],
            'uids.*' => ['required', 'string', 'max:64', 'regex:/^[0-9.]+$/'],
            'copies' => ['nullable', 'integer', 'min:1', 'max:20'],
            'with_reports' => ['nullable', 'boolean'],
        ]);
        $user = $request->user();
        if ($quota = $this->overQuota($user)) {
            return response()->json(['message' => $quota[1]], $quota[0]);
        }
        $patientId = Patient::currentIdFor((int) $v['patient_id']);
        $uids = array_values(array_unique($v['uids']));
        $allowed = PacsStudy::uidsForPatient($patientId)->all();
        abort_if(array_diff($uids, $allowed) !== [], 403, 'Solo se graban estudios de este paciente.');
        foreach ($uids as $uid) {
            abort_unless(ImagingScope::allowsUid($user, $uid), 403, 'Solo se graban las imágenes de tu sede.');
        }
        $pacs = PacsStudy::whereIn('study_instance_uid', $uids)->whereNotNull('orthanc_id')->get(['id', 'study_instance_uid']);
        abort_if($pacs->pluck('study_instance_uid')->unique()->count() !== count($uids), 422,
            'Algún estudio no está en el índice del PACS todavía; espera al siguiente ligado.');

        // Informes: los estudios de la app ligados a esos UID, si el usuario puede consultar sus resultados.
        $reportStudies = [];
        if (($v['with_reports'] ?? true) && Gate::allows('consultar-interpretaciones')) {
            $reportStudies = Study::where('patient_id', $patientId)
                ->where(fn ($q) => $q->whereIn('pacs_study_uid', $uids)
                    ->orWhereHas('pacsStudies', fn ($p) => $p->whereIn('pacs_studies.study_instance_uid', $uids)))
                ->get()
                ->filter(fn (Study $s) => $user->can('viewResults', $s))
                ->pluck('id')->values()->all();
        }

        $job = DiscJob::create([
            'uuid' => (string) Str::uuid(),
            'patient_id' => $patientId,
            'requested_by' => $user->id,
            'status' => DiscJob::PENDING,
            'publisher' => config('medios.disc.publisher') === 'carpeta' ? 'carpeta' : 'descarga',
            'copies' => (int) ($v['copies'] ?? 1),
            'pacs_study_ids' => $pacs->pluck('id')->values()->all(),
            'report_study_ids' => $reportStudies,
        ]);
        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'DISC_JOB_REQUESTED',
            'description' => 'Solicitud de disco DICOM',
            'patient_id' => $patientId,
            'model_type' => DiscJob::class,
            'model_id' => $job->id,
            'new_values' => ['studies' => count($uids), 'reports' => count($reportStudies), 'publisher' => $job->publisher],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        // Se arma al terminar la respuesta (en el mismo proceso, con un tope de armados a la vez en toda la
        // instalación) o, con MEDIOS_DISC_ARMAR_EN_PETICION=false, solo desde rad:discos (fuera de PHP-FPM).
        $this->dispatchBuild($job->id);

        if ($request->wantsJson()) {
            return response()->json(['job' => $this->present($job->load('patient', 'requester'))], 201);
        }

        return redirect()->route('medios.discos.index')->with('success', 'Disco en cola. Aparece aquí cuando esté listo.');
    }

    /** GET /medios/discos/{job}: estado (la pantalla lo consulta mientras se arma). */
    public function show(Request $request, DiscJob $discJob): JsonResponse
    {
        abort_unless($this->allows($request->user(), $discJob), 404);

        return response()->json(['job' => $this->present($discJob->load('patient', 'requester'))], 200, ['Cache-Control' => 'no-store']);
    }

    /** GET /medios/discos/{job}/iso: imagen para grabar en la estación (numeral 53). */
    public function download(Request $request, DiscJob $discJob): BinaryFileResponse
    {
        abort_unless($this->allows($request->user(), $discJob), 404);
        abort_unless($discJob->status === DiscJob::READY && $discJob->iso_path, 404, 'La imagen no está disponible.');
        $disk = Storage::disk((string) config('medios.disc.disk'));
        abort_unless($disk->exists($discJob->iso_path), 404, 'La imagen ya se limpió; vuelve a pedir el disco.');

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'DISC_ISO_DOWNLOAD',
            'description' => 'Descarga de la imagen ISO de un disco DICOM',
            'patient_id' => $discJob->patient_id,
            'model_type' => DiscJob::class,
            'model_id' => $discJob->id,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->download($disk->path($discJob->iso_path), $discJob->volume_label.'.iso', [
            'Content-Type' => 'application/x-iso9660-image',
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /** POST /medios/discos/{job}/reintentar: un trabajo con error vuelve a la cola. */
    public function retry(Request $request, DiscJob $discJob): RedirectResponse
    {
        abort_unless($this->allows($request->user(), $discJob), 404);
        abort_unless($discJob->status === DiscJob::FAILED, 422, 'Solo se reintenta un disco con error.');
        if ($quota = $this->overQuota($request->user())) {
            return back()->withErrors(['disc' => $quota[1]]);
        }
        $discJob->forceFill(['status' => DiscJob::PENDING, 'error' => null, 'finished_at' => null])->save();
        $this->dispatchBuild($discJob->id);

        return back()->with('success', 'Disco de nuevo en cola.');
    }

    private function dispatchBuild(int $jobId): void
    {
        if ((bool) config('medios.disc.build_in_request', true)) {
            dispatch(fn () => app(DiscJobProcessor::class)->process(DiscJob::find($jobId)))->afterResponse();
        }
    }

    /**
     * Cuotas de discos (revisión de seguridad 2.0, B2): discos en cola por persona y en la instalación, MB de ISO
     * guardadas, y espacio para uno más sin tocar la reserva del disco.
     *
     * @return array{0: int, 1: string}|null código HTTP y motivo, o null si cabe
     */
    private function overQuota(User $user): ?array
    {
        $limits = UsageLimits::for($user);
        if (! $limits->discEnabled) {
            return [403, 'El grabado de discos está apagado en este demo.'];
        }
        $active = [DiscJob::PENDING, DiscJob::BUILDING];
        if (DiscJob::where('requested_by', $user->id)->whereIn('status', $active)->count() >= $limits->discActivePerUser) {
            return [429, 'Ya tienes discos en cola: espera a que terminen.'];
        }
        if (DiscJob::whereIn('status', $active)->count() >= $limits->discActiveTotal) {
            return [429, 'Hay muchos discos en cola; intenta en unos minutos.'];
        }
        $ready = fn () => DiscJob::where('status', DiscJob::READY)->whereNotNull('iso_path');
        if ((int) $ready()->where('requested_by', $user->id)->sum('size_bytes') >= $limits->bytes($limits->discReadyUserMb)) {
            return [429, 'Tus imágenes ISO guardadas ya ocupan lo permitido; se liberan solas al caducar.'];
        }
        if ((int) $ready()->sum('size_bytes') >= $limits->bytes($limits->discReadyTotalMb)) {
            return [429, 'El servidor tiene demasiadas imágenes ISO guardadas; intenta más tarde.'];
        }
        if (! DiskSpace::fits(Storage::disk((string) config('medios.disc.disk'))->path((string) config('medios.disc.dir')), $limits->bytes($limits->discCapacityMb) * 2)) {
            return [503, 'El servidor no tiene espacio libre suficiente para armar un disco; intenta más tarde.'];
        }

        return null;
    }

    /** Ve el trabajo quien puede ver TODAS sus imágenes (misma regla que el visor). */
    private function allows(User $user, DiscJob $job): bool
    {
        if (ImagingScope::seesAll($user)) {
            return true;
        }
        $uids = PacsStudy::whereIn('id', $job->pacs_study_ids ?? [])->pluck('study_instance_uid');

        return $uids->isNotEmpty() && $uids->every(fn ($uid) => ImagingScope::allowsUid($user, (string) $uid));
    }

    private function present(DiscJob $j): array
    {
        return [
            'id' => $j->id,
            'patient' => ['id' => $j->patient_id, 'full_name' => $j->patient?->full_name],
            'requested_by' => $j->requester?->name,
            'status' => $j->status,
            'status_label' => DiscJob::LABELS[$j->status] ?? $j->status,
            'publisher' => $j->publisher,
            'copies' => $j->copies,
            'studies' => count($j->pacs_study_ids ?? []),
            'reports' => $j->reports_count ?? count($j->report_study_ids ?? []),
            'instances' => $j->instances_count,
            'size_mb' => $j->size_bytes ? round($j->size_bytes / 1048576, 1) : null,
            'label' => $j->volume_label,
            'error' => $j->error,
            'created_at' => $j->created_at?->toIso8601String(),
            'download_url' => $j->status === DiscJob::READY && $j->iso_path ? route('medios.discos.iso', $j) : null,
        ];
    }
}
