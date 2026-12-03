<?php

declare(strict_types=1);

namespace App\Domain\Pacs\Viewer;

use App\Models\User;
use App\Support\DiskSpace;
use App\Support\PublicDemo;
use App\Support\QuotaLedger;
use App\Support\UsageLimits;

/**
 * Cuota diaria de lo que el visor guarda (GSPS, KO y capturas secundarias), por persona y en toda la instalación,
 * y en el demo público también por IP, en bytes de los objetos que de verdad se escriben (revisión de seguridad
 * 2.0, B2). Se lleva en la caché con QuotaLedger; si la caché se vacía, la cuenta vuelve a cero, y la reserva de
 * disco sigue protegiendo.
 *
 * La reserva es atómica (QuotaLedger): antes se revisaba el contador y se sumaba después, sin candado, y las
 * peticiones simultáneas pasaban todas del tope (segunda revisión de seguridad 2.0, ViewerQuota.php:26-37).
 */
final class ViewerQuota
{
    private const MB = 1048576;

    /**
     * Reserva $bytes antes de guardar. Si el guardado falla después, se devuelven con release().
     *
     * @return list<string> las llaves reservadas (para release)
     *
     * @throws ViewerObjectException 429 si se pasa, 507 si tocaría la reserva de disco
     */
    public static function consume(User $user, int $bytes, ?string $localDir = null): array
    {
        $bytes = max(0, $bytes);
        $limits = UsageLimits::for($user);
        $day = now()->format('Ymd');
        $topes = [];
        if (PublicDemo::appliesTo($user)) {
            $ipMb = max(0, (int) config('demo.publico_limites.viewer_ip_mb_day', 10));
            $topes["visor-bytes:{$day}:ip:".QuotaLedger::ipKey()] = [$ipMb * self::MB, 'Ya guardaste desde el visor lo permitido por hoy en el demo desde esta conexión.'];
        }
        $topes["visor-bytes:{$day}:u{$user->id}"] = [$limits->bytes($limits->viewerUserMbDay), 'Ya guardaste desde el visor lo permitido por hoy.'];
        $topes["visor-bytes:{$day}:total"] = [$limits->bytes($limits->viewerTotalMbDay), 'El servidor ya guardó desde el visor lo permitido por hoy; intenta mañana.'];

        $error = QuotaLedger::reserve('visor', $topes, $bytes);
        if ($error !== null) {
            throw new ViewerObjectException($error, 429);
        }
        if ($localDir !== null && ! DiskSpace::fits($localDir, $bytes)) {
            QuotaLedger::release(array_keys($topes), $bytes);
            throw new ViewerObjectException('El servidor no tiene espacio libre suficiente; intenta más tarde.', 507);
        }

        return array_keys($topes);
    }

    /** Devuelve lo reservado de un objeto que no se llegó a guardar. @param list<string> $keys */
    public static function release(array $keys, int $bytes): void
    {
        QuotaLedger::release($keys, $bytes);
    }
}
