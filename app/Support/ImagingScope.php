<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\PacsStudy;
use App\Models\Study;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Imágenes del PACS por sede (decisión de producto, 2026-10-24):
 *  - los MÉDICOS (radiólogos e intérpretes) y quien ve todas las unidades (Admin, Dirección) ven las
 *    imágenes de cualquier sede: el expediente es uno solo y se comparan estudios;
 *  - recepción, técnicos y los demás puestos, solo las de su sede.
 *
 * La sede de un StudyInstanceUID es la de los estudios de la app ligados a él; si todavía no está ligado,
 * la que le asignó el ligado PACS (PacsStudy::visibleTo: sin sede segura, solo la unidad principal).
 * Abrir imágenes de una sede que no es la propia queda en `audit_log` con un nombre estable.
 */
final class ImagingScope
{
    /** Nombre estable de la acción en audit_log: no cambiarlo. */
    public const ACTION = 'IMAGES_OTHER_BRANCH_VIEW';

    /** Puestos médicos que ven imágenes de todas las sedes. */
    public const ALL_BRANCH_ROLES = [UserRole::MEDICO, UserRole::DOCTOR_EXTERNO, UserRole::RADIOLOGO_MAESTRO, UserRole::RADIOLOGO_RESIDENTE];

    /** Segundos que se memorizan las sedes de un UID (OHIF pide el mismo estudio cientos de veces). */
    public const CACHE_SECONDS = 300;

    public static function seesAll(User $user): bool
    {
        // El puesto primero: no consulta la base (seesAllBranches lee los permisos de vista).
        return in_array($user->role, self::ALL_BRANCH_ROLES, true) || $user->seesAllBranches();
    }

    /** ¿Puede ver las imágenes de este estudio de la app? */
    public static function allowsStudy(User $user, Study $study): bool
    {
        return self::allowsStudyWrite($user, $study)
            // Acceso temporal vigente a ese estudio (matriz 2, renglón 15).
            || \App\Models\StudyAccessGrant::allows($user, $study);
    }

    /**
     * ¿Puede escribir en las imágenes de este estudio (GSPS, KO, capturas del visor)? La sede de allowsStudy()
     * SIN el acceso temporal, que «solo permite ver el estudio y sus imágenes» (matriz 2, renglón 15).
     */
    public static function allowsStudyWrite(User $user, Study $study): bool
    {
        return self::seesAll($user) || ($user->branch_id !== null && (int) $user->branch_id === (int) $study->branch_id);
    }

    /** ¿Puede ver este StudyInstanceUID? */
    public static function allowsUid(User $user, string $uid): bool
    {
        return self::uidScope($user, $uid, true);
    }

    /** ¿Puede escribir en este StudyInstanceUID? La regla de allowsUid() sin el acceso temporal. */
    public static function allowsUidWrite(User $user, string $uid): bool
    {
        return self::uidScope($user, $uid, false);
    }

    private static function uidScope(User $user, string $uid, bool $withGrant): bool
    {
        if (self::seesAll($user)) {
            return true;
        }
        if ($user->branch_id === null) {
            return $withGrant && \App\Models\StudyAccessGrant::allowsUid($user, $uid);
        }

        $branches = self::branchesOfUid($uid);
        if ($branches !== []) {
            // O acceso temporal vigente a un estudio con ese UID (matriz 2, renglón 15), solo para ver.
            return in_array((int) $user->branch_id, $branches, true)
                || ($withGrant && \App\Models\StudyAccessGrant::allowsUid($user, $uid));
        }

        // Sin estudio de la app ligado: manda la sede que le asignó el ligado (bandeja de revisión).
        return PacsStudy::visibleTo($user)->where('study_instance_uid', $uid)->exists();
    }

    /**
     * Unidades de los estudios de la app ligados al UID: los que lo tienen como principal
     * (`studies.pacs_study_uid`) y los ligados desde el PACS (`pacs_study_links`), lo mismo que
     * Study::withPacsUid. Son dos búsquedas con índice (C-3 de la prueba de carga): el `OR EXISTS` del
     * scope recorría todo `studies` en cada frame que pedía un técnico o recepción. Se memoriza
     * CACHE_SECONDS por UID y se olvida al cambiar una liga o la sede de un estudio (forgetUid).
     *
     * @return list<int>
     */
    public static function branchesOfUid(string $uid): array
    {
        return Cache::remember(self::cacheKey($uid), self::CACHE_SECONDS, function () use ($uid) {
            $direct = Study::where('pacs_study_uid', $uid)->pluck('branch_id');
            $linked = PacsStudy::query()
                ->join('pacs_study_links', 'pacs_study_links.pacs_study_id', '=', 'pacs_studies.id')
                ->join('studies', 'studies.id', '=', 'pacs_study_links.study_id')
                ->where('pacs_studies.study_instance_uid', $uid)
                ->pluck('studies.branch_id');

            return $direct->merge($linked)->map(fn ($id) => (int) $id)->unique()->values()->all();
        });
    }

    /**
     * Olvida las sedes memorizadas de esos UID. Corre al confirmar la transacción en curso: antes, una
     * petición del visor podría volver a memorizar lo que todavía no cambia.
     */
    public static function forgetUid(?string ...$uids): void
    {
        $uids = array_values(array_unique(array_filter($uids, fn ($uid) => $uid !== null && $uid !== '')));
        if ($uids === []) {
            return;
        }

        DB::afterCommit(function () use ($uids) {
            foreach ($uids as $uid) {
                Cache::forget(self::cacheKey($uid));
            }
        });
    }

    private static function cacheKey(string $uid): string
    {
        return 'pacs.sedes.'.$uid;
    }

    /**
     * Bitácora: alguien con unidad propia abre imágenes cuyos estudios son de otra sede.
     *
     * @param  list<string>  $uids
     */
    public static function recordIfOtherBranch(Request $request, User $user, array $uids, ?int $patientId, ?int $studyId = null): void
    {
        if ($user->branch_id === null) {
            return;
        }
        $branches = collect($uids)->flatMap(fn ($uid) => self::branchesOfUid($uid))->unique()->values()->all();
        $others = array_values(array_diff($branches, [(int) $user->branch_id]));
        if ($others === []) {
            return;
        }

        AuditLog::create([
            'user_id' => $user->id,
            'action' => self::ACTION,
            'patient_id' => $patientId,
            'study_id' => $studyId,
            'description' => 'Apertura de imágenes de otra sede',
            'new_values' => ['user_branch_id' => (int) $user->branch_id, 'study_branch_ids' => $others, 'uids' => count($uids)],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
