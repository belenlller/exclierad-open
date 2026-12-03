<?php

declare(strict_types=1);

namespace App\Domain\Colaboracion;

use App\Models\CollabSession;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Último estado del visor de una sesión, para quien entra tarde: disposición, estado de cada visor y anotaciones
 * vigentes. Vive en caché mientras dura la sesión (no es dato clínico que deba guardarse) y se borra al terminar.
 *
 * Cada pieza va en su propia llave (disposición, cada visor, cada anotación) para que un cambio del visor sea una
 * sola escritura sin candado: son hasta 15 por segundo por estación. La disposición y los visores tienen un número
 * fijo de llaves (1 + 32), cada una de a lo más `state_max_bytes`.
 *
 * Las anotaciones llevan presupuesto (segunda revisión de seguridad 2.0, S2: con CACHE_STORE=database cada
 * anotación quedaba como fila de la MySQL compartida, hasta 500 por sesión de 8 KB y sin límite de sesiones): a lo
 * más `state_max_annotations` (100) y `state_session_max_bytes` (512 KB sumando lo guardado) por sesión. El índice
 * guarda el tamaño de cada una y se actualiza bajo candado al agregar, cambiar o quitar. Lo que no cabe se rechaza
 * (apply devuelve false y el controlador responde 413) en lugar de crecer.
 */
final class CollabState
{
    public const KINDS = ['layout', 'view', 'ann'];

    /** Visores por estación: p0 a p31 (la cuadrícula de OHIF llega a 4x4; MPR + 3D son 4). */
    public const MAX_VIEWS = 32;

    public static function get(CollabSession $session): array
    {
        $p = self::prefix($session);
        $viewKeys = array_map(fn ($i) => $p.'view.p'.$i, range(0, self::MAX_VIEWS - 1));
        $index = self::index($p);
        $annKeys = array_map(fn ($u) => $p.'ann.'.$u, array_map('strval', array_keys($index)));
        $values = Cache::many(array_merge([$p.'layout'], $viewKeys, $annKeys));

        $views = [];
        foreach ($viewKeys as $i => $key) {
            if (is_array($values[$key] ?? null)) {
                $views['p'.$i] = $values[$key];
            }
        }
        $anns = [];
        foreach ($annKeys as $key) {
            if (is_array($values[$key] ?? null)) {
                $anns[$values[$key]['u'] ?? substr($key, strlen($p.'ann.'))] = $values[$key];
            }
        }

        return ['layout' => is_array($values[$p.'layout'] ?? null) ? $values[$p.'layout'] : null, 'views' => $views, 'anns' => $anns];
    }

    /**
     * Aplica un mensaje de estado ya validado (kind y payload) sobre la foto guardada.
     *
     * @return bool false si la anotación no cabe en el presupuesto de la sesión (no se guardó nada)
     */
    public static function apply(CollabSession $session, string $kind, array $payload): bool
    {
        $p = self::prefix($session);
        $ttl = now()->addHours(max(1, (int) config('colaboracion.session_hours', 12)));
        if ($kind === 'layout') {
            Cache::put($p.'layout', $payload, $ttl);

            return true;
        }
        if ($kind === 'view') {
            $k = $payload['k'] ?? null;
            if (is_string($k) && preg_match('/^p(\d{1,2})$/', $k, $m) === 1 && (int) $m[1] < self::MAX_VIEWS) {
                Cache::put($p.'view.'.$k, $payload, $ttl);
            }

            return true;
        }
        $op = $payload['op'] ?? null;
        $uid = $op === 'del' ? ($payload['u'] ?? null) : ($payload['a']['u'] ?? null);
        if (! in_array($op, ['add', 'mod', 'del'], true) || ! is_string($uid) || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $uid) !== 1) {
            return true; // mensaje que no cambia la foto: se reparte igual que antes
        }
        $bytes = $op === 'del' ? 0 : strlen((string) json_encode($payload['a'] ?? null));
        $maxAnns = max(1, (int) config('colaboracion.state_max_annotations', 100));
        $maxBytes = max(1, (int) config('colaboracion.state_session_max_bytes', 524288));

        try {
            return Cache::lock('collab.lock.'.$session->uuid, 5)->block(3, function () use ($p, $uid, $op, $payload, $ttl, $bytes, $maxAnns, $maxBytes) {
                $index = self::index($p);
                if ($op === 'del') {
                    Cache::forget($p.'ann.'.$uid);
                    unset($index[$uid]);
                    self::putIndex($p, $index, $ttl);

                    return true;
                }
                if ($op === 'mod' && ! isset($index[$uid])) {
                    return true; // cambio de una anotación que ya no está: no la revive
                }
                $next = $index;
                $next[$uid] = $bytes;
                if (count($next) > $maxAnns || array_sum($next) > $maxBytes) {
                    return false;
                }
                Cache::put($p.'ann.'.$uid, $payload['a'], $ttl);
                self::putIndex($p, $next, $ttl);

                return true;
            });
        } catch (LockTimeoutException) {
            return false;
        }
    }

    /** Bytes guardados de las anotaciones de la sesión (para pruebas y diagnóstico). */
    public static function annotationBytes(CollabSession $session): int
    {
        return (int) array_sum(self::index(self::prefix($session)));
    }

    public static function forget(CollabSession $session): void
    {
        $p = self::prefix($session);
        foreach (array_keys(self::index($p)) as $uid) {
            Cache::forget($p.'ann.'.$uid);
        }
        foreach (range(0, self::MAX_VIEWS - 1) as $i) {
            Cache::forget($p.'view.p'.$i);
        }
        Cache::forget($p.'anns');
        Cache::forget($p.'layout');
    }

    /**
     * Índice de anotaciones: uid => bytes guardados. En la caché va como lista de pares [uid, bytes] (un uid numérico
     * como llave de arreglo se volvería entero). Acepta el formato anterior (lista de uid) contando 0 bytes, para no
     * perder las anotaciones de una sesión abierta antes del cambio.
     *
     * @return array<string, int>
     */
    private static function index(string $p): array
    {
        $raw = Cache::get($p.'anns');
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $item) {
            if (is_string($item)) {
                $out[$item] = 0;
            } elseif (is_array($item) && is_string($item[0] ?? null)) {
                $out[$item[0]] = (int) ($item[1] ?? 0);
            }
        }

        return $out;
    }

    /** @param array<string, int> $index */
    private static function putIndex(string $p, array $index, mixed $ttl): void
    {
        $pairs = [];
        foreach ($index as $uid => $bytes) {
            $pairs[] = [(string) $uid, (int) $bytes];
        }
        Cache::put($p.'anns', $pairs, $ttl);
    }

    private static function prefix(CollabSession $session): string
    {
        return 'collab.state.'.$session->uuid.'.';
    }
}
