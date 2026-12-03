<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Libreta de cuotas en bytes por día (UploadQuota y ViewerQuota). Reserva de forma atómica en varios contadores a
 * la vez (por cuenta, por IP y en toda la instalación): bajo un candado de la caché suma primero y, si algún
 * contador pasa de su tope, devuelve lo sumado. Revisar y sumar después dejaba pasar las subidas simultáneas
 * (segunda revisión de seguridad 2.0: N7 en UploadQuota y la misma carrera en ViewerQuota). El candado hace falta
 * porque el `increment` del almacén de archivos de Laravel no es atómico; con base de datos o Redis sí lo es.
 *
 * Los contadores viven en la caché con el limitador de Laravel y vencen en 24 horas: si la caché se vacía vuelven a
 * cero, y la reserva de disco (DiskSpace) sigue protegiendo.
 */
final class QuotaLedger
{
    public const TTL = 86400;

    /**
     * Reserva $bytes en todos los contadores o en ninguno.
     *
     * @param  array<string, array{0: int, 1: string}>  $limits  llave => [tope en bytes, mensaje si se pasa]
     * @return string|null null si cupo; si no, el mensaje del primer tope que se pasó (nada queda descontado)
     */
    public static function reserve(string $lock, array $limits, int $bytes): ?string
    {
        $bytes = max(0, $bytes);
        try {
            return Cache::lock('cuota:'.$lock, 10)->block(5, function () use ($limits, $bytes) {
                $done = [];
                foreach ($limits as $key => [$max, $message]) {
                    $done[] = $key;
                    if (RateLimiter::increment($key, self::TTL, $bytes) > $max) {
                        self::release($done, $bytes);

                        return $message;
                    }
                }

                return null;
            });
        } catch (LockTimeoutException) {
            return 'El servidor está recibiendo muchas subidas a la vez; intenta en un momento.';
        }
    }

    /** Devuelve lo reservado de algo que al final no se guardó. @param list<string> $keys */
    public static function release(array $keys, int $bytes): void
    {
        foreach ($keys as $key) {
            RateLimiter::decrement($key, self::TTL, max(0, $bytes));
        }
    }

    /** Bytes ya usados hoy en un contador. */
    public static function used(string $key): int
    {
        return (int) RateLimiter::attempts($key);
    }

    /**
     * Llave de la IP de quien pide: la dirección IPv4 completa o el prefijo /64 de una IPv6 (una sola conexión
     * casera recibe un /64 entero, así que contar por dirección dejaría rotar sin fin). Se guarda como hash: la caché
     * no necesita la IP. Sin IP, una llave fija.
     *
     * La IP sale de REMOTE_ADDR: config/trustedproxy.php solo cree en X-Forwarded-For si viene de la misma
     * máquina (nginx), así que un visitante no la cambia con una cabecera.
     */
    public static function ipKey(?string $ip = null): string
    {
        $ip ??= request()->ip();
        if (! is_string($ip) || $ip === '') {
            return 'sin-ip';
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $bin = inet_pton($ip);
            $ip = $bin === false ? $ip : bin2hex(substr($bin, 0, 8)).'::/64';
        }

        return substr(hash('sha256', 'ip|'.$ip), 0, 24);
    }
}
