<?php

namespace App\Domain\Media\Disc;

use App\Models\AuditLog;
use App\Models\DiscJob;
use App\Support\PublicDemo;
use App\Support\UsageLimits;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Cola de discos: toma un trabajo pendiente, lo arma y lo entrega a su salida; revisa los que están en el
 * robot; limpia las ISO viejas. Lo llaman la pantalla (después de responder) y `rad:discos` (LaunchDaemon).
 */
class DiscJobProcessor
{
    public function __construct(private readonly DiscBuilder $builder) {}

    public static function publisher(string $name): DiscPublisher
    {
        return $name === 'carpeta' ? new HotFolderPublisher : new DownloadPublisher;
    }

    /**
     * Arma un trabajo si sigue pendiente, sin pasar de `medios.disc.parallel` armados a la vez en toda la instalación
     * (revisión de seguridad 2.0, B2: cada armado ocupa un proceso de PHP-FPM o de rad:discos por minutos). Si no hay
     * lugar, el trabajo se queda en cola y lo toma quien termine el suyo o rad:discos. Quien arma, al terminar sigue
     * con lo que quedó en cola (hasta `medios.disc.drain`), para que el disco salga aunque rad:discos no esté instalado.
     */
    public function process(DiscJob $job): DiscJob
    {
        $slot = $this->buildSlot();
        if ($slot === null) {
            return $job->fresh() ?? $job;
        }
        try {
            $job = $this->build($job);
            for ($i = 0; $i < (int) config('medios.disc.drain', 5); $i++) {
                $next = DiscJob::where('status', DiscJob::PENDING)->oldest('id')->first();
                if ($next === null) {
                    break;
                }
                $this->build($next);
            }
        } finally {
            $slot->release();
        }

        return $job;
    }

    /** Uno de los N lugares de armado (candado de caché), o null si están todos ocupados. */
    private function buildSlot(): ?\Illuminate\Contracts\Cache\Lock
    {
        for ($i = 0; $i < max(1, (int) config('medios.disc.parallel', 1)); $i++) {
            $lock = Cache::lock('rad-discos-armado-'.$i, 3600);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    /** Arma un trabajo si sigue pendiente (lo «toma» con una actualización condicionada). */
    private function build(DiscJob $job): DiscJob
    {
        $claimed = DiscJob::whereKey($job->id)->where('status', DiscJob::PENDING)
            ->update(['status' => DiscJob::BUILDING, 'started_at' => now(), 'error' => null]);
        if ($claimed !== 1) {
            return $job->fresh();
        }
        $job->refresh();
        $publisher = self::publisher($job->publisher);
        @set_time_limit(0); // un DVD lleno tarda; corre después de responder o desde rad:discos

        try {
            $built = $this->builder->build($job, $publisher->wantsIso());
            $status = $publisher->submit($job, $built);
            $job->fill([
                'status' => $status,
                'volume_label' => $built['label'],
                'iso_path' => $built['iso'] && $status === DiscJob::READY ? $this->relative($built['iso']) : null,
                'size_bytes' => $built['bytes'],
                'instances_count' => $built['instances'],
                'reports_count' => $built['reports'],
                'finished_at' => $status === DiscJob::READY ? now() : null,
            ])->save();
            if ($status !== DiscJob::READY && $built['iso']) {
                File::delete($built['iso']); // ya está en la carpeta del robot
            }
            $this->audit($job, 'DISC_JOB_BUILT', 'Disco DICOM armado ('.$job->publisher.')');
        } catch (Throwable $e) {
            Log::warning('Disco DICOM: falló el armado', ['job' => $job->id, 'error' => $e->getMessage()]);
            $job->forceFill(['status' => DiscJob::FAILED, 'error' => mb_substr($e->getMessage(), 0, 1000), 'finished_at' => now()])->save();
            // Todo el trabajo, no solo tmp: el árbol a medio armar puede pesar lo que el medio (reintentar lo rehace).
            File::deleteDirectory(Storage::disk((string) config('medios.disc.disk'))->path($job->workDir()));
        }

        return $job;
    }

    /** Revisa los trabajos en el robot. */
    public function pollRobots(): int
    {
        $changed = 0;
        foreach (DiscJob::where('status', DiscJob::AT_ROBOT)->get() as $job) {
            try {
                $res = self::publisher($job->publisher)->poll($job);
            } catch (Throwable $e) {
                Log::warning('Disco DICOM: no se pudo revisar el robot', ['job' => $job->id, 'error' => $e->getMessage()]);

                continue;
            }
            if ($res !== null) {
                $job->forceFill(['status' => $res['status'], 'error' => $res['error'], 'finished_at' => now()])->save();
                $this->audit($job, $res['status'] === DiscJob::BURNED ? 'DISC_JOB_BURNED' : 'DISC_JOB_FAILED', 'Resultado del robot de quemado');
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * Borra las carpetas de trabajo (ISO incluida) de los discos terminados: pasados $days días para todos o, sin
     * $days, las horas de la cuota de quien lo pidió (UsageLimits: 7 días, o menos en el demo público).
     */
    public function cleanup(?int $days = null): int
    {
        $n = 0;
        $disk = Storage::disk((string) config('medios.disc.disk'));
        $hoursByUser = [];
        $minHours = $days !== null ? $days * 24 : min(
            (int) config('medios.disc.keep_days', 7) * 24,
            PublicDemo::enabled() ? (int) config('demo.publico_limites.disc_keep_hours', 6) : PHP_INT_MAX,
        );
        DiscJob::whereIn('status', [DiscJob::READY, DiscJob::BURNED, DiscJob::FAILED])
            ->where('updated_at', '<', now()->subHours($minHours))
            ->each(function (DiscJob $job) use ($disk, &$n, $days, &$hoursByUser) {
                $hours = $days !== null ? $days * 24
                    : ($hoursByUser[(int) $job->requested_by] ??= UsageLimits::forUserId($job->requested_by)->discKeepHours);
                if ($job->updated_at !== null && $job->updated_at->gt(now()->subHours($hours))) {
                    return;
                }
                if ($disk->exists($job->workDir())) {
                    $disk->deleteDirectory($job->workDir());
                    $n++;
                }
                $job->forceFill(['iso_path' => null])->save();
            });

        return $n;
    }

    private function relative(string $abs): string
    {
        $root = rtrim(Storage::disk((string) config('medios.disc.disk'))->path(''), '/').'/';

        return str_starts_with($abs, $root) ? substr($abs, strlen($root)) : $abs;
    }

    private function audit(DiscJob $job, string $action, string $desc): void
    {
        AuditLog::create([
            'user_id' => $job->requested_by,
            'action' => $action,
            'description' => $desc,
            'patient_id' => $job->patient_id,
            'model_type' => DiscJob::class,
            'model_id' => $job->id,
            'new_values' => ['status' => $job->status, 'studies' => count($job->pacs_study_ids ?? []), 'reports' => $job->reports_count],
        ]);
    }
}
