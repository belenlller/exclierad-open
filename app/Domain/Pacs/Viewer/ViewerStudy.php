<?php

declare(strict_types=1);

namespace App\Domain\Pacs\Viewer;

use App\Domain\Clinical\Services\LocalDicomService;
use App\Models\Study;
use App\Models\StudyImage;
use App\Models\User;
use App\Support\ImagingScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Un StudyInstanceUID abierto en el visor y de dónde viene: del PACS (Orthanc) o de un ZIP DICOM cargado a la
 * app (LOCAL-{id}, que el visor conoce por el UID real que deja en caché `DicomWebController::launch`).
 * Resuelve los estudios de la app ligados, el alcance por sede y los datos de paciente y estudio que copian
 * los objetos nuevos (GSPS, KO, película).
 */
final class ViewerStudy
{
    /** @param  Collection<int, Study>  $studies */
    private function __construct(
        public readonly string $uid,
        public readonly string $source,
        public readonly ?string $localUid,
        public readonly Collection $studies,
    ) {}

    public static function valid(string $uid): bool
    {
        return (bool) preg_match('/^[0-9]+(\.[0-9]+){1,40}$/', $uid) && strlen($uid) <= 64;
    }

    public static function resolve(string $uid): ?self
    {
        if (! self::valid($uid)) {
            return null;
        }
        // Un UID del PACS nunca se resuelve como ZIP local (revisión de seguridad 2.0, I9).
        $local = LocalUidMap::resolve($uid);
        if ($local !== null) {
            $id = (int) preg_replace('/^(LOCAL|LEGACY)-/', '', $local);
            $study = str_starts_with($local, 'LOCAL-') ? StudyImage::query()->find($id)?->study : null;

            return new self($uid, 'local', $local, collect($study ? [$study] : []));
        }

        return new self($uid, 'pacs', null, Study::withPacsUid($uid)->get());
    }

    /** Mismo criterio que el proxy DICOMweb: `ver-imagenes` y la sede (ImagingScope). */
    public function allows(User $user): bool
    {
        if (! Gate::forUser($user)->allows('ver-imagenes')) {
            return false;
        }
        if ($this->source === 'local') {
            return $this->studies->isNotEmpty() && $this->studies->every(fn (Study $s) => ImagingScope::allowsStudy($user, $s));
        }

        return ImagingScope::allowsUid($user, $this->uid);
    }

    /**
     * Escribir en el estudio desde el visor (GSPS, KO, capturas secundarias): la regla de allows() SIN el acceso
     * temporal, que «solo permite ver el estudio y sus imágenes» (matriz 2, renglón 15; revisión del 23-nov).
     */
    public function allowsWrite(User $user): bool
    {
        if (! Gate::forUser($user)->allows('ver-imagenes')) {
            return false;
        }
        if ($this->source === 'local') {
            return $this->studies->isNotEmpty() && $this->studies->every(fn (Study $s) => ImagingScope::allowsStudyWrite($user, $s));
        }

        return ImagingScope::allowsUidWrite($user, $this->uid);
    }

    public function firstStudy(): ?Study
    {
        return $this->studies->first();
    }

    /**
     * Paciente y estudio tal como vienen en el DICOM (no los de la app): los objetos nuevos deben coincidir
     * con las imágenes que referencian.
     *
     * @return array<string, string|null>
     */
    public function header(PacsObjectStore $store): array
    {
        $h = $this->source === 'local' ? $this->localHeader($store) : $store->orthancStudyHeader($this->uid);
        if ($h === null) {
            throw new ViewerObjectException('No se encontró el estudio en el PACS.', 404);
        }

        return $h + ['study_uid' => $this->uid];
    }

    /** @return array<string, string|null>|null */
    private function localHeader(PacsObjectStore $store): ?array
    {
        $svc = app(LocalDicomService::class);
        $index = $svc->resolveStudy((string) $this->localUid)['index'];
        foreach ($index['studies'][$this->uid]['series'] ?? [] as $series) {
            foreach ($series['instances'] ?? [] as $inst) {
                if (is_file($inst['path'] ?? '')) {
                    return $store->headerFromFile($inst['path']);
                }
            }
        }

        return null;
    }
}
