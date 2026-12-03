<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;

/**
 * Cuota diaria de lo que las personas suben y queda en el disco del servidor fuera de medios y del visor
 * (esos tienen UsageLimits y ViewerQuota):
 *
 *  - ARCHIVOS: imágenes del editor de informes, documentos del paciente, notas de voz de la colaboración,
 *    catálogos CIE por CSV, adjuntos del expediente y de la solicitud, el PDF de patología de una biopsia y los
 *    objetos no DICOM que se mandan al PACS;
 *  - DICOM: «Adjuntar DICOM» a un estudio (subida directa y por partes, /studies/{id}/dicom/*).
 *
 * Para todas las cuentas: nada deja el disco por debajo de la reserva (`medios.min_free_mb`, DiskSpace).
 * Con el demo público (PublicDemo, toda cuenta fuera de DEMO_PUBLICO_ADMINS), además, un tope de MB por día por
 * cuenta, por IP y en toda la instalación (`demo.publico_limites`); 0 en el tope por cuenta apaga la función
 * (403). Las cuentas del demo las comparten todos los visitantes de un mismo perfil: el tope por IP es el que
 * evita que un solo visitante agote el del perfil para los demás.
 */
final class UploadQuota
{
    public const ARCHIVOS = 'archivos';

    public const DICOM = 'adjuntar-dicom';

    private const MB = 1048576;

    /** ¿Puede esta cuenta usar la función? (falso solo en el demo público con el tope en 0) */
    public static function allows(?User $user, string $kind): bool
    {
        return ! PublicDemo::appliesTo($user) || self::limits($kind)['user'] > 0;
    }

    /** Bytes que le quedan hoy a la cuenta desde esta IP (PHP_INT_MAX fuera del demo público). */
    public static function remaining(?User $user, string $kind): int
    {
        if (! PublicDemo::appliesTo($user)) {
            return PHP_INT_MAX;
        }
        $left = PHP_INT_MAX;
        foreach (self::keys($user, $kind) as $key => [$max]) {
            $left = min($left, $max - QuotaLedger::used($key));
        }

        return max(0, $left);
    }

    /**
     * Reserva $bytes antes de procesar la subida. Responde 403 (apagado en el demo), 429 (tope del día) o 507
     * (reserva de disco) con un mensaje en español; lo rechazado no queda descontado. La reserva es atómica en los
     * tres contadores a la vez (QuotaLedger).
     */
    public static function consume(?User $user, string $kind, int $bytes, ?string $dir = null): void
    {
        $bytes = max(0, $bytes);
        $keys = [];
        if (PublicDemo::appliesTo($user)) {
            abort_if(self::limits($kind)['user'] <= 0, 403, $kind === self::DICOM
                ? 'En el demo público no se adjuntan archivos DICOM; los estudios de demostración ya están en el PACS.'
                : 'En el demo público esta función está apagada.');
            $topes = self::keys($user, $kind);
            $error = QuotaLedger::reserve('subidas:'.$kind, $topes, $bytes);
            abort_if($error !== null, 429, $error);
            $keys = array_keys($topes);
        }
        if (! DiskSpace::fits($dir ?? storage_path('app'), $bytes)) {
            QuotaLedger::release($keys, $bytes);
            abort(507, 'El servidor no tiene espacio libre suficiente; intenta más tarde.');
        }
    }

    /**
     * Tope de un solo archivo en el demo público, en bytes (PHP_INT_MAX fuera de él): documentos del paciente,
     * objetos no DICOM y el ZIP de «Adjuntar DICOM» llevan uno menor que el de la instalación porque se leen o se
     * descomprimen enteros al procesarlos.
     */
    public static function maxFileBytes(?User $user, string $what): int
    {
        if (! PublicDemo::appliesTo($user)) {
            return PHP_INT_MAX;
        }
        $d = (array) config('demo.publico_limites', []);
        $mb = match ($what) {
            'documento' => (int) ($d['documento_mb'] ?? 5),
            'no-dicom' => (int) ($d['nodicom_mb'] ?? 10),
            'dicom' => (int) ($d['adjuntar_dicom_archivo_mb'] ?? 25),
            default => (int) ($d['archivo_mb'] ?? 10),
        };

        return max(0, $mb) * self::MB;
    }

    /** Aborta con 413 si el archivo pasa del tope de un solo archivo del demo público. */
    public static function assertFileSize(?User $user, string $what, int $bytes): void
    {
        $max = self::maxFileBytes($user, $what);
        abort_if($bytes > $max, 413, 'En el demo público cada archivo puede pesar hasta '.intdiv($max, self::MB).' MB.');
    }

    /** @return array<string, array{0: int, 1: string}> contadores del día con su tope en bytes y su mensaje */
    private static function keys(User $user, string $kind): array
    {
        $l = self::limits($kind);
        $day = now()->format('Ymd');

        return [
            "subidas:{$kind}:{$day}:ip:".QuotaLedger::ipKey() => [$l['ip'] * self::MB, 'Ya subiste lo permitido por hoy en el demo desde esta conexión.'],
            "subidas:{$kind}:{$day}:u{$user->id}" => [$l['user'] * self::MB, 'Este perfil del demo ya subió lo permitido por hoy; prueba con otro perfil o mañana.'],
            "subidas:{$kind}:{$day}:total" => [$l['total'] * self::MB, 'El demo ya recibió lo permitido por hoy; intenta mañana.'],
        ];
    }

    /** @return array{user: int, ip: int, total: int} MB por día por cuenta, por IP y en toda la instalación */
    private static function limits(string $kind): array
    {
        $d = (array) config('demo.publico_limites', []);
        $mb = fn (string $k, int $default) => max(0, (int) ($d[$k] ?? $default));

        return $kind === self::DICOM
            ? ['user' => $mb('adjuntar_dicom_mb_dia', 50), 'ip' => $mb('adjuntar_dicom_ip_mb_dia', 25), 'total' => $mb('adjuntar_dicom_total_mb_dia', 150)]
            : ['user' => $mb('archivos_mb_dia', 30), 'ip' => $mb('archivos_ip_mb_dia', 10), 'total' => $mb('archivos_total_mb_dia', 150)];
    }
}
