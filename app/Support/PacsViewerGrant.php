<?php

namespace App\Support;

use App\Models\ResultToken;
use App\Models\Study;

/**
 * Enlace firmado (HMAC-SHA256) que abre el visor de imágenes para UN estudio durante ≤30 min.
 * Patrón de enlace firmado para el gateway del visor, con dos
 * correcciones para pacientes:
 *  - el permiso va atado a un StudyInstanceUID (la cookie de la guía servía para todo el PACS);
 *  - va atado a la sesión que lo pidió: el enlace copiado a otro navegador no abre nada.
 *
 * Formato: base64url(json) . "." . base64url(hmac). La cookie `pacs_gw` lleva ese mismo valor, sin
 * cifrar (lo protege la firma), para que lo valide el proxy de Laravel o el `auth_request` de nginx.
 * Las credenciales de Orthanc nunca viajan: se inyectan del lado del servidor.
 */
class PacsViewerGrant
{
    public const COOKIE = 'pacs_gw';

    /** Tope duro: ningún enlace firmado dura más de 30 minutos, diga lo que diga la configuración. */
    public const MAX_TTL_SECONDS = 1800;

    /** Un estudio de la app con más StudyInstanceUID que esto es un error de ligado, no un caso real. */
    public const MAX_UIDS = 12;

    public function ttl(): int
    {
        $ttl = (int) config('services.pacs.viewer_ttl', 900);

        return max(60, min($ttl, self::MAX_TTL_SECONDS));
    }

    /**
     * Firma el permiso para un estudio (id interno + StudyInstanceUID) y una sesión. Si lo pidió una
     * sesión de enlace, lleva también el id del token: revocarlo corta el visor de inmediato. Si el
     * estudio tiene varios StudyInstanceUID en el PACS (`$moreUids`), el permiso cubre esos y nada más.
     *
     * @param  list<string>  $moreUids
     */
    public function issue(int $studyId, string $studyUid, string $sessionId, ?int $tokenId = null, array $moreUids = []): string
    {
        $payload = [
            'v' => 1,
            'uid' => $studyUid,
            'sid' => $studyId,
            'tid' => $tokenId,
            'exp' => now()->getTimestamp() + $this->ttl(),
            'ses' => $this->sessionBinding($sessionId),
        ];
        $uids = array_values(array_unique([$studyUid, ...$moreUids]));
        if (count($uids) > 1) {
            $payload['uids'] = array_slice($uids, 0, self::MAX_UIDS);
        }
        $p64 = $this->b64url(json_encode($payload, JSON_UNESCAPED_SLASHES));

        return $p64.'.'.$this->b64url(hash_hmac('sha256', $p64, $this->secret(), true));
    }

    /**
     * Valida firma, caducidad y sesión. Devuelve el payload o null (firma alterada, vencido, de otra
     * sesión o mal formado: todo es 401 para quien lo presenta).
     */
    public function verify(?string $grant, ?string $sessionId): ?array
    {
        if (! is_string($grant) || $grant === '' || strlen($grant) > 2048 || substr_count($grant, '.') !== 1) {
            return null;
        }

        [$p64, $s64] = explode('.', $grant, 2);
        $expected = hash_hmac('sha256', $p64, $this->secret(), true);
        $given = $this->b64urlDecode($s64);
        if ($given === null || ! hash_equals($expected, $given)) {
            return null;
        }

        $json = $this->b64urlDecode($p64);
        $payload = $json !== null ? json_decode($json, true) : null;
        if (! is_array($payload) || ($payload['v'] ?? null) !== 1
            || ! is_string($payload['uid'] ?? null) || ! preg_match('/^[0-9.]{1,128}$/', $payload['uid'])
            || ! is_int($payload['sid'] ?? null) || ! is_int($payload['exp'] ?? null)
            || ! (is_int($payload['tid'] ?? null) || ($payload['tid'] ?? null) === null)) {
            return null;
        }

        if (array_key_exists('uids', $payload) && ! $this->validUidList($payload['uids'], $payload['uid'])) {
            return null;
        }

        if ($payload['exp'] <= now()->getTimestamp() || $payload['exp'] > now()->getTimestamp() + self::MAX_TTL_SECONDS) {
            return null;
        }

        if ($sessionId === null || ! hash_equals($this->sessionBinding($sessionId), (string) ($payload['ses'] ?? ''))) {
            return null;
        }

        return $payload;
    }

    /** StudyInstanceUID que cubre un permiso ya validado. @return list<string> */
    public static function uidsOf(array $payload): array
    {
        return $payload['uids'] ?? [$payload['uid']];
    }

    /**
     * ¿El permiso sigue respaldado por la base? El estudio conserva esos StudyInstanceUID (principal o
     * ligados desde el PACS) y, si vino de un enlace, el token sigue vigente (no revocado, bloqueado ni
     * vencido) y es de ese estudio. Quitar una liga en la bandeja corta el visor de inmediato.
     */
    public function stillAuthorized(array $payload): bool
    {
        $study = Study::find($payload['sid'], ['id', 'pacs_study_uid']);
        if (! $study || array_diff(self::uidsOf($payload), $study->pacsUids()) !== []) {
            return false;
        }

        if ($payload['tid'] !== null) {
            $token = ResultToken::find($payload['tid']);

            return $token !== null && $token->isValid() && (int) $token->study_id === (int) $payload['sid'];
        }

        return true;
    }

    private function validUidList(mixed $uids, string $primary): bool
    {
        if (! is_array($uids) || ! array_is_list($uids) || count($uids) < 2 || count($uids) > self::MAX_UIDS || ! in_array($primary, $uids, true)) {
            return false;
        }
        foreach ($uids as $uid) {
            if (! is_string($uid) || ! preg_match('/^[0-9.]{1,128}$/', $uid)) {
                return false;
            }
        }

        return true;
    }

    /** Secreto compartido (PACS_VIEWER_SECRET); sin él, uno derivado de APP_KEY (solo vale si valida Laravel). */
    private function secret(): string
    {
        $secret = (string) config('services.pacs.viewer_secret');

        return $secret !== '' ? $secret : hash_hmac('sha256', 'pacs-viewer-grant', (string) config('app.key'), true);
    }

    private function sessionBinding(string $sessionId): string
    {
        return substr(hash_hmac('sha256', 'ses|'.$sessionId, $this->secret()), 0, 32);
    }

    private function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private function b64urlDecode(string $s): ?string
    {
        if ($s === '' || ! preg_match('/^[A-Za-z0-9_-]+$/', $s)) {
            return null;
        }
        $decoded = base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4), true);

        return $decoded === false ? null : $decoded;
    }
}
