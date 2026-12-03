<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\User;

/**
 * Modo demostración vs. base en vivo (patrón común de los sistemas de la familia Exclie).
 *
 *  - `clinic_live` ("esta base ya tiene datos reales", por defecto false). Encendida:
 *      · no se ofrecen accesos rápidos y POST /demo-login responde 404;
 *      · las cuentas demo (users.is_demo) no entran ni con contraseña (y su sesión se cierra);
 *      · los seeders de demostración no siembran nada.
 *    Las cuentas NO se borran: solo se bloquean.
 *  - `demo_quick_access_enabled` (por defecto true): muestra u oculta los accesos rápidos.
 *
 * Los perfiles del acceso rápido viven AQUÍ (servidor). El login solo recibe key, puesto y una
 * línea de descripción: nunca correos ni contraseñas en el JS público.
 */
final class DemoAccess
{
    public const CLINIC_LIVE = 'clinic_live';

    public const QUICK_ACCESS = 'demo_quick_access_enabled';

    /**
     * Perfiles de un RIS-PACS → cuenta demo que los representa (DemoUsersSeeder).
     *
     * @var array<string, array{email: string, label: string, description: string}>
     */
    public const PROFILES = [
        'direccion' => [
            'email' => 'admin@exclierad.test',
            'label' => 'Dirección',
            'description' => 'Tablero, finanzas, reportes, usuarios y configuración.',
        ],
        'administracion' => [
            'email' => 'recep@exclierad.test',
            'label' => 'Administración / Facturación',
            'description' => 'Cobranza, corte de caja, facturación CFDI y catálogos.',
        ],
        'recepcion' => [
            'email' => 'recepcion@exclierad.test',
            'label' => 'Recepción y caja',
            'description' => 'Agenda, registro de pacientes, cobro y entrega de resultados.',
        ],
        'tecnico' => [
            'email' => 'tecnico@exclierad.test',
            'label' => 'Técnico radiólogo',
            'description' => 'Lista de trabajo, adquisición, imágenes DICOM e insumos.',
        ],
        'medico' => [
            'email' => 'radiologo@exclierad.test',
            'label' => 'Médico radiólogo',
            'description' => 'Interpretación, dictado, firma y visor de imágenes.',
        ],
        'maestra' => [
            'email' => 'maestro@exclierad.test',
            'label' => 'Radióloga maestra',
            'description' => 'Hospital Escuela: revisa, corrige y califica a residentes.',
        ],
        'residente' => [
            'email' => 'residente@exclierad.test',
            'label' => 'Residente',
            'description' => 'Hospital Escuela: practica interpretaciones y gana logros.',
        ],
    ];

    /** ¿La base ya tiene datos reales? */
    public static function clinicLive(): bool
    {
        return (bool) Setting::get(self::CLINIC_LIVE, false);
    }

    /** ¿Se ofrecen los accesos rápidos? (nunca con la base en vivo) */
    public static function quickAccessEnabled(): bool
    {
        return ! self::clinicLive() && (bool) Setting::get(self::QUICK_ACCESS, true);
    }

    /** ¿Pueden correr los seeders de demostración? (no con la base en vivo) */
    public static function seedingAllowed(): bool
    {
        try {
            return ! self::clinicLive();
        } catch (\Throwable) {
            // Sin tabla settings aún (base recién creada): no hay datos reales que proteger.
            return true;
        }
    }

    /** ¿Esta cuenta tiene prohibido entrar? (cuenta demo con la base en vivo) */
    public static function blocksLogin(?User $user): bool
    {
        return $user !== null && (bool) $user->is_demo && self::clinicLive();
    }

    /**
     * Perfiles para la pantalla de login: solo los que tienen su cuenta demo activa.
     * Sin correos ni contraseñas: key, puesto y descripción.
     *
     * @return array<int, array{key: string, label: string, description: string}>
     */
    public static function profilesForLogin(): array
    {
        if (! self::quickAccessEnabled()) {
            return [];
        }

        $available = User::query()
            ->whereIn('email', array_map(self::email(...), array_column(self::PROFILES, 'email')))
            ->where('is_demo', true)
            ->where('active', true)
            ->pluck('email')
            ->all();

        $out = [];
        foreach (self::PROFILES as $key => $p) {
            if (in_array(self::email($p['email']), $available, true)) {
                $out[] = ['key' => $key, 'label' => $p['label'], 'description' => $p['description']];
            }
        }

        return $out;
    }

    /** Cuenta demo activa de un perfil, o null. */
    public static function accountFor(string $profile): ?User
    {
        $email = self::PROFILES[$profile]['email'] ?? null;
        if ($email === null) {
            return null;
        }

        return User::where('email', self::email($email))->where('is_demo', true)->where('active', true)->first();
    }

    /**
     * Correo real de una cuenta demo: las constantes usan el dominio por defecto (`exclierad.test`)
     * y aquí se cambia por `brand.demo_email_domain` (DEMO_EMAIL_DOMAIN), para que un demo con la
     * marca de otro centro no muestre "exclierad" en Usuarios.
     */
    public static function email(string $default): string
    {
        $domain = (string) config('brand.demo_email_domain', 'exclierad.test');

        return preg_replace('/@exclierad\.test$/', '@'.$domain, $default) ?? $default;
    }
}
