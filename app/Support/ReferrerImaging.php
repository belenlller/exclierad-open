<?php

namespace App\Support;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Imágenes e informes para el médico referente (numerales 14 y 66 de la cédula de licitación).
 *
 * Es un permiso propio, separado de `ver-imagenes` y del esquema de maestro y residente:
 *  - lo enciende el centro (ajuste `referrer_imaging_enabled`, apagado por omisión);
 *  - se retira a un médico en particular (`users.referrer_imaging_revoked_at`);
 *  - solo cubre la cuenta Médico referente (rol DOCTOR) ligada a su ficha (`users.doctor_id`), activa;
 *  - el alcance es el de AccountScope: los estudios que él envió (`studies.doctor_id`), de cualquier sede.
 *
 * Con el permiso apagado, el referente queda como antes: consulta sus informes aprobados y no ve imágenes.
 * Cada consulta queda en `audit_log` con los nombres estables de abajo.
 */
final class ReferrerImaging
{
    /** Ajuste del centro (tabla settings). */
    public const SETTING = 'referrer_imaging_enabled';

    /** Nombres estables de la bitácora: no cambiarlos. */
    public const ACTION_VIEW = 'REFERRER_IMAGES_VIEW';

    public const ACTION_EXPEDIENTE = 'REFERRER_EXPEDIENTE_VIEW';

    public const ACTION_DICOMWEB = 'REFERRER_DICOMWEB_ACCESS';

    public const ACTION_DENIED = 'REFERRER_IMAGES_DENIED';

    public const ACTION_REPORTS = 'REFERRER_REPORTS_VIEW';

    public const ACTION_SETTING = 'REFERRER_IMAGING_SETTING';

    public const ACTION_USER = 'REFERRER_IMAGING_USER';

    /** Una consulta DICOMweb del mismo estudio por el mismo médico se anota una vez cada tanto (OHIF pide cientos). */
    public const DICOMWEB_LOG_SECONDS = 1800;

    public static function centerEnabled(): bool
    {
        return (bool) Setting::get(self::SETTING, false);
    }

    /** ¿Es la cuenta Médico referente? (Con o sin el permiso: decide qué regla le toca.) */
    public static function isReferrer(?User $user): bool
    {
        return $user?->role === UserRole::DOCTOR;
    }

    /** ¿Tiene hoy el permiso? Centro encendido, cuenta activa ligada a su ficha y sin retiro. */
    public static function allows(?User $user): bool
    {
        return self::isReferrer($user)
            && $user->active !== false
            && $user->doctor_id !== null
            && $user->referrer_imaging_revoked_at === null
            && self::centerEnabled();
    }

    /** ¿Puede ver las imágenes de este estudio de la app? Solo los que él envió y no cancelados. */
    public static function allowsStudy(?User $user, ?Study $study): bool
    {
        return $study !== null && self::allows($user)
            && (AccountScope::allows($user, $study) || \App\Models\StudyAccessGrant::allows($user, $study))
            && ! self::isCancelled($study);
    }

    /**
     * ¿Puede ver este StudyInstanceUID? Debe estar ligado (principal o liga del PACS) a un estudio que él
     * envió. Un UID sin estudio de la app ligado no lo abre nunca.
     */
    public static function allowsUid(?User $user, string $uid): bool
    {
        return self::allows($user) && $uid !== ''
            && (Study::withPacsUid($uid)->where('doctor_id', $user->doctor_id)
                ->where('status', '!=', StudyStatus::CANCELADO->value)->exists()
                // O acceso temporal vigente a un estudio con ese UID (matriz 2, renglón 15).
                || \App\Models\StudyAccessGrant::allowsUid($user, $uid));
    }

    private static function isCancelled(Study $study): bool
    {
        $status = $study->status instanceof StudyStatus ? $study->status : StudyStatus::tryFrom((int) $study->status);

        return $status === StudyStatus::CANCELADO;
    }

    /**
     * Estudios del referente para ese paciente (los que él envió), con su sede.
     *
     * @return \Illuminate\Database\Eloquent\Builder<Study>
     */
    public static function studiesOfPatient(User $user, int $patientId)
    {
        return AccountScope::apply(Study::query()->where('patient_id', $patientId), $user);
    }

    /** Anota en la bitácora una consulta del referente. */
    public static function record(Request $request, User $user, string $action, ?int $patientId, ?int $studyId, string $description, array $extra = []): void
    {
        AuditLog::create([
            'user_id' => $user->id,
            'action' => $action,
            'description' => $description,
            'patient_id' => $patientId,
            'study_id' => $studyId,
            'new_values' => (self::isReferrer($user) ? ['doctor_id' => (int) $user->doctor_id] : []) + $extra,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }

    /**
     * Consulta DICOMweb directa (QIDO, WADO o metadata): una línea por médico, estudio y media hora, para
     * que la bitácora diga quién vio qué sin guardar cada cuadro que pide el visor.
     *
     * @param  list<string>  $uids
     * @param  ?Study  $local  el estudio dueño de un DICOM subido (LOCAL-/LEGACY-), si lo hay
     */
    public static function recordDicomWeb(Request $request, User $user, array $uids, bool $allowed, ?Study $local = null): void
    {
        foreach ($uids as $uid) {
            $key = 'referente-dw:'.($allowed ? 'ok' : 'no').':'.$user->id.':'.sha1($uid);
            if (! Cache::add($key, 1, self::DICOMWEB_LOG_SECONDS)) {
                continue;
            }
            // DICOM subido (LOCAL-/LEGACY-): el estudio llega de fuera; del PACS, el suyo ligado a ese UID.
            $study = $local ?? Study::withPacsUid($uid)->where('doctor_id', $user->doctor_id)->first(['id', 'patient_id', 'doctor_id']);
            if ($study !== null && ! $allowed && (int) $study->doctor_id !== (int) $user->doctor_id) {
                $study = null; // un intento sobre un estudio ajeno no ancla la bitácora a ese paciente
            }
            self::record($request, $user, $allowed ? self::ACTION_DICOMWEB : self::ACTION_DENIED,
                $study?->patient_id, $study?->id,
                $allowed ? 'Consulta de imágenes del médico referente (DICOMweb)' : 'Intento de abrir imágenes de un estudio que no envió',
                ['uid' => $uid, 'path' => '/'.ltrim($request->path(), '/')]);
        }
    }
}
