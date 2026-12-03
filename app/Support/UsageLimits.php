<?php

namespace App\Support;

use App\Models\User;

/**
 * Cuánto disco puede ocupar cada persona y toda la instalación con lo que sube o arma: importaciones de medios,
 * discos DICOM (ISO) y objetos que guarda el visor (revisión de seguridad 2.0, B2).
 *
 * Los topes base salen de `medios.quota`; con el demo público (PublicDemo) y una cuenta demo, de
 * `demo.publico_limites`, y siempre gana el menor. 0 en un tope de tamaño de la importación apaga la función.
 * Los totales «de la instalación» suman lo de todas las personas.
 */
final class UsageLimits
{
    private const MB = 1048576;

    private function __construct(
        public readonly bool $demo,
        /** MB por importación de medios (0 = la importación está apagada). */
        public readonly int $importMb,
        /** Importaciones abiertas (subiendo o analizadas) por persona. */
        public readonly int $importOpenPerUser,
        /** MB que puede ocupar una persona con sus importaciones abiertas. */
        public readonly int $importUserMb,
        /** MB de todas las importaciones abiertas de la instalación. */
        public readonly int $importTotalMb,
        /** Horas tras las que una importación que no se envió se limpia (rad:medios-limpiar). */
        public readonly int $importHours,
        public readonly bool $discEnabled,
        public readonly int $discCapacityMb,
        /** Discos pendientes o armándose, por persona y en toda la instalación. */
        public readonly int $discActivePerUser,
        public readonly int $discActiveTotal,
        /** MB de ISO listas para descargar, por persona y en toda la instalación. */
        public readonly int $discReadyUserMb,
        public readonly int $discReadyTotalMb,
        /** Horas que se guarda una ISO lista (rad:discos --limpiar). */
        public readonly int $discKeepHours,
        /** MB por día que el visor puede guardar (GSPS, KO y capturas), por persona y en toda la instalación. */
        public readonly int $viewerUserMbDay,
        public readonly int $viewerTotalMbDay,
        /** ¿Se guardan capturas secundarias (reformateo, imagen digitalizada)? Son lo más pesado del visor. */
        public readonly bool $viewerCaptures,
        /** Imágenes por serie de capturas secundarias (una petición). */
        public readonly int $viewerCaptureImages = 200,
    ) {}

    public static function forUserId(?int $userId): self
    {
        return self::for($userId ? User::find($userId) : null);
    }

    public static function for(?User $user): self
    {
        $q = (array) config('medios.quota', []);
        $base = [
            'importMb' => (int) config('medios.import.max_mb', 2048),
            'importOpenPerUser' => (int) ($q['import_open_per_user'] ?? 5),
            'importUserMb' => (int) ($q['import_user_mb'] ?? 8192),
            'importTotalMb' => (int) ($q['import_total_mb'] ?? 40960),
            'importHours' => (int) ($q['import_hours'] ?? 24),
            'discEnabled' => true,
            'discCapacityMb' => (int) config('medios.disc.capacity_mb', 4480),
            'discActivePerUser' => (int) ($q['disc_active_per_user'] ?? 3),
            'discActiveTotal' => (int) ($q['disc_active_total'] ?? 10),
            'discReadyUserMb' => (int) ($q['disc_ready_user_mb'] ?? 20480),
            'discReadyTotalMb' => (int) ($q['disc_ready_total_mb'] ?? 102400),
            'discKeepHours' => (int) config('medios.disc.keep_days', 7) * 24,
            'viewerUserMbDay' => (int) ($q['viewer_user_mb_day'] ?? 2048),
            'viewerTotalMbDay' => (int) ($q['viewer_total_mb_day'] ?? 20480),
            'viewerCaptures' => true,
            'viewerCaptureImages' => 200,
        ];
        if (! PublicDemo::appliesTo($user)) {
            return new self(false, ...$base);
        }

        $d = (array) config('demo.publico_limites', []);
        $min = fn (string $key, string $demoKey) => min($base[$key], max(0, (int) ($d[$demoKey] ?? $base[$key])));

        return new self(
            true,
            importMb: $min('importMb', 'import_mb'),
            importOpenPerUser: $min('importOpenPerUser', 'import_open_per_user'),
            importUserMb: $min('importUserMb', 'import_user_mb'),
            importTotalMb: $min('importTotalMb', 'import_total_mb'),
            importHours: $min('importHours', 'import_hours'),
            discEnabled: (bool) ($d['discs'] ?? true),
            discCapacityMb: $min('discCapacityMb', 'disc_capacity_mb'),
            discActivePerUser: $min('discActivePerUser', 'disc_active_per_user'),
            discActiveTotal: $min('discActiveTotal', 'disc_active_total'),
            discReadyUserMb: $min('discReadyUserMb', 'disc_ready_user_mb'),
            discReadyTotalMb: $min('discReadyTotalMb', 'disc_ready_total_mb'),
            discKeepHours: $min('discKeepHours', 'disc_keep_hours'),
            viewerUserMbDay: $min('viewerUserMbDay', 'viewer_user_mb_day'),
            viewerTotalMbDay: $min('viewerTotalMbDay', 'viewer_total_mb_day'),
            viewerCaptures: (bool) ($d['viewer_captures'] ?? true),
            viewerCaptureImages: $min('viewerCaptureImages', 'viewer_capture_images'),
        );
    }

    public function bytes(int $mb): int
    {
        return $mb * self::MB;
    }
}
