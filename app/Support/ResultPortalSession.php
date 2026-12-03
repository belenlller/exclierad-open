<?php

namespace App\Support;

use App\Models\Patient;
use App\Models\ResultToken;
use App\Models\Study;
use Carbon\Carbon;

/**
 * Sesión que abre un enlace del portal tras el 2º factor. Está ACOTADA AL ESTUDIO DEL TOKEN
 * (el historial completo solo con cuenta) y vive mientras el token siga
 * vigente: si el staff lo revoca, si vence o si pasan `portal.token_session_minutes`, la sesión
 * muere en la siguiente petición. Ver docs/portal-resultados.md.
 *
 * `patient_auth_id` se conserva como llave (la usan el alta de cuenta y pruebas previas).
 */
class ResultPortalSession
{
    public const PENDING_KEYS = ['pending_token_id', 'pending_study_id', 'pending_patient_id'];

    public const KEYS = ['patient_auth_id', 'portal_token_id', 'portal_study_id', 'portal_started_at', 'highlight_study_id'];

    /** Token abierto, pendiente del 2º factor (sin PHI todavía). */
    public static function startPending(ResultToken $token): void
    {
        self::forget();
        session([
            'pending_token_id' => $token->id,
            'pending_study_id' => $token->study_id,
            'pending_patient_id' => Patient::currentIdFor((int) $token->study->patient_id),
        ]);
    }

    public static function pendingToken(): ?ResultToken
    {
        $id = session('pending_token_id');

        return $id ? ResultToken::find($id) : null;
    }

    public static function forgetPending(): void
    {
        session()->forget(self::PENDING_KEYS);
    }

    /** 2º factor superado: sesión nueva (id regenerado) acotada al estudio del token. */
    public static function start(ResultToken $token, int $patientId): void
    {
        self::forgetPending();
        session()->regenerate();
        session([
            'patient_auth_id' => $patientId,
            'portal_token_id' => $token->id,
            'portal_study_id' => $token->study_id,
            'portal_started_at' => now()->getTimestamp(),
        ]);
    }

    /**
     * El token de la sesión, si la sesión sigue siendo válida; si no, la cierra y devuelve null.
     */
    public static function token(): ?ResultToken
    {
        $tokenId = session('portal_token_id');
        $studyId = session('portal_study_id');
        $startedAt = session('portal_started_at');

        if (! $tokenId || ! $studyId || ! $startedAt || ! session()->has('patient_auth_id')) {
            if (session()->has('patient_auth_id')) {
                self::forget();
            }

            return null;
        }

        $token = ResultToken::find($tokenId);
        $maxMinutes = (int) config('portal.token_session_minutes', 60);
        $tooOld = Carbon::createFromTimestamp((int) $startedAt)->addMinutes($maxMinutes)->isPast();

        if (! $token || ! $token->isValid() || (int) $token->study_id !== (int) $studyId || $tooOld) {
            self::forget();

            return null;
        }

        return $token;
    }

    /** El estudio de la sesión de enlace (o null si no hay sesión válida). */
    public static function study(): ?Study
    {
        return self::token()?->study;
    }

    /** ¿La sesión de enlace da acceso a este estudio? Solo al del token. */
    public static function allows(Study $study): bool
    {
        $token = self::token();

        return $token !== null && (int) $token->study_id === (int) $study->id;
    }

    public static function forget(): void
    {
        session()->forget([...self::KEYS, ...self::PENDING_KEYS]);
    }
}
