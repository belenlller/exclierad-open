<?php

namespace App\Domain\Pacs\Viewer;

use App\Domain\Clinical\Services\LocalDicomService;
use App\Models\PacsStudy;
use App\Models\Study;
use App\Models\StudyImage;
use Illuminate\Support\Facades\Cache;

/**
 * StudyInstanceUID real de un ZIP DICOM subido a un estudio → su LOCAL-{id}, para que el visor lo abra por su UID.
 *
 * La caché es global (todos los usuarios), así que un UID que ya es de un estudio del PACS, o de otro ZIP, nunca
 * se reasigna: si no, quien sube un ZIP con el StudyInstanceUID de un estudio real del PACS hacía que durante 24 h
 * todos vieran las imágenes del ZIP en lugar de las del PACS, y los GSPS y KO se guardaban junto al ZIP
 * (revisión de seguridad 2.0, I9). Al leer, un UID del PACS tampoco se resuelve como local (filas viejas).
 */
final class LocalUidMap
{
    private const TTL = 86400;

    /**
     * Liga el UID real a ese ZIP. false si el UID es de un estudio del PACS o ya es de otro ZIP vigente. Revisar y
     * escribir van bajo un candado por UID: dos ZIP con el mismo UID abiertos a la vez no se lo quedan los dos.
     */
    public static function claim(string $realUid, string $localUid): bool
    {
        try {
            return Cache::lock('dicomweb.uid.lock.'.sha1($realUid), 10)->block(5, function () use ($realUid, $localUid) {
                if (! self::canClaim($realUid, $localUid)) {
                    return false;
                }
                Cache::put(self::key($realUid), $localUid, self::TTL);

                return true;
            });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return false;
        }
    }

    /** ¿Ese ZIP podría ligarse al UID? (sin escribir; para revisar antes de abrir una sesión sobre él) */
    public static function canClaim(string $realUid, string $localUid): bool
    {
        if (self::isPacsUid($realUid)) {
            return false;
        }
        $current = Cache::get(self::key($realUid));

        return ! (is_string($current) && $current !== $localUid && self::stillExists($current));
    }

    /** Olvida la liga de un UID si apunta a ese ZIP (al retirar el ZIP, p. ej. en demo:restablecer). */
    public static function forgetLocal(string $realUid, string $localUid): void
    {
        if (Cache::get(self::key($realUid)) === $localUid) {
            Cache::forget(self::key($realUid));
        }
    }

    /** LOCAL-{id} de ese UID, o null si no es de un ZIP (o si es de un estudio del PACS). */
    public static function resolve(string $realUid): ?string
    {
        $local = Cache::get(self::key($realUid));
        if (! is_string($local) || ! LocalDicomService::isLocalUid($local)) {
            return null;
        }

        return self::isPacsUid($realUid) ? null : $local;
    }

    public static function isPacsUid(string $uid): bool
    {
        return PacsStudy::query()->where('study_instance_uid', $uid)->exists()
            || Study::query()->withPacsUid($uid)->exists();
    }

    private static function stillExists(string $localUid): bool
    {
        if (! str_starts_with($localUid, 'LOCAL-')) {
            return LocalDicomService::isLocalUid($localUid);
        }

        return StudyImage::query()->whereKey((int) substr($localUid, 6))->exists();
    }

    private static function key(string $uid): string
    {
        return "dicomweb.uid.{$uid}";
    }
}
