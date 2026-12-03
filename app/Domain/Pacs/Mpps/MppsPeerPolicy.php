<?php

namespace App\Domain\Pacs\Mpps;

use App\Models\Equipment;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Quién puede hablarle al receptor MPPS (revisión de seguridad 2.0, I4): el AE que llama tiene que ser el AE Title
 * de un equipo activo y, con `dicom.mpps.require_equipment_ip` (por omisión), la conexión tiene que venir de la IP
 * de ese equipo. El AE que llama lo escribe quien se conecta; la IP es lo que lo ata a la modalidad.
 */
final class MppsPeerPolicy
{
    public static function allows(string $callingAet, ?string $peerIp): bool
    {
        if (! (bool) config('dicom.mpps.require_known_ae', true)) {
            return true;
        }
        $calling = trim($callingAet);
        if ($calling === '') {
            return false;
        }
        $equipment = Equipment::query()->active()->whereNotNull('ae_title')->get(['id', 'ae_title', 'ip_address'])
            ->filter(fn (Equipment $e) => strcasecmp(trim((string) $e->ae_title), $calling) === 0);
        if ($equipment->isEmpty()) {
            return false;
        }
        $requireIp = (bool) config('dicom.mpps.require_equipment_ip', true);

        return $equipment->contains(function (Equipment $e) use ($peerIp, $requireIp) {
            $ip = trim((string) $e->ip_address);
            if ($ip === '') {
                return ! $requireIp;
            }

            return $peerIp !== null && $peerIp !== '' && IpUtils::checkIp($peerIp, $ip);
        });
    }

    /** «1.2.3.4:5678» o «[::1]:5678» → IP. */
    public static function ipOf(?string $peer): ?string
    {
        if ($peer === null || $peer === '') {
            return null;
        }
        // El último «:» separa el puerto (también en IPv6, con o sin corchetes).
        $pos = strrpos($peer, ':');

        return trim($pos === false ? $peer : substr($peer, 0, $pos), '[]');
    }
}
