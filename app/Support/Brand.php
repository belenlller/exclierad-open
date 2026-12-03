<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Marca resuelta (fuente única: config/brand.php + ajuste `company_name`).
 *
 * Todo lo que el usuario ve de la marca —nombre del producto, del centro, logotipo, colores,
 * leyendas de impresos— sale de aquí, para que cada instalación (o demo de un prospecto)
 * cambie la imagen con variables BRAND_* sin tocar código. Se consume con el helper global
 * `brand()`, con la prop compartida de Inertia `brand` y en las vistas Blade/PDF/correos.
 *
 * Colores: se validan como hex y se calcula el color de texto legible sobre el primario
 * (blanco o slate-900) y un tono de barra lateral lo bastante oscuro para el texto claro
 * del menú. Así un color de marca claro u oscuro nunca deja texto ilegible.
 */
final class Brand
{
    /** Respaldos del DESIGN-SYSTEM (teal-600 / slate-900). */
    public const FALLBACK_PRIMARY = '#0d9488';

    public const FALLBACK_NAV = '#0f172a';

    /** Tonos derivados del DESIGN-SYSTEM para los colores por defecto (teal-700 / slate-800). */
    private const FALLBACK_PRIMARY_HOVER = '#0f766e';

    private const FALLBACK_NAV_2 = '#1e293b';

    private const WHITE = '#ffffff';

    private const SLATE_900 = '#0f172a';

    /** Texto secundario del menú lateral (slate-300): debe leerse sobre la barra. */
    private const NAV_TEXT = '#cbd5e1';

    /**
     * Contraste mínimo para usar texto BLANCO sobre el primario. 3:1 es el mínimo WCAG para
     * texto de botón semibold y componentes de UI; con él, el teal-600 del diseño conserva
     * su texto blanco. Si el primario es más claro, el texto pasa a slate-900.
     */
    private const MIN_CONTRAST_WHITE_ON_PRIMARY = 3.0;

    /** Contraste mínimo (AA, texto normal) del texto del menú sobre la barra lateral. */
    private const MIN_CONTRAST_NAV = 4.5;

    /** Bienvenida del login por giro (se sustituye con BRAND_LOGIN_*). */
    private const LOGIN_TEXTS = [
        'imagen' => [
            'headline' => 'La plataforma clínica para tu centro de imagen.',
            'intro' => 'Agenda, recepción, cobro, lista de trabajo, interpretación y entrega de resultados: en un solo lugar, rápido y ordenado.',
            'features' => ['Recepción y caja en tiempo real', 'Worklist DICOM y visor de imágenes', 'Interpretación, firma y portal de resultados'],
        ],
        'hemodialisis' => [
            'headline' => 'La plataforma clínica para tu unidad de hemodiálisis.',
            'intro' => 'Agenda, recepción, cobro, sesiones de hemodiálisis y notas clínicas: en un solo lugar, rápido y ordenado.',
            'features' => ['Recepción y caja en tiempo real', 'Sesiones de hemodiálisis con monitoreo y nota firmada', 'Expediente del paciente en un solo lugar'],
        ],
    ];

    /** Valor de una clave (o todo el arreglo resuelto si $key es null). */
    public static function get(?string $key = null, mixed $default = null): mixed
    {
        $all = self::all();

        return $key === null ? $all : ($all[$key] ?? $default);
    }

    /** Marca completa ya resuelta (sin rutas de disco: solo URLs y textos públicos). */
    public static function all(): array
    {
        $c = (array) config('brand', []);

        $primary = self::hex($c['color_primary'] ?? null, self::FALLBACK_PRIMARY);
        $nav = self::darkEnoughForNav(self::hex($c['color_nav'] ?? null, self::FALLBACK_NAV));
        $clinic = self::clinicName();
        $vendor = self::text($c['vendor'] ?? '');
        $product = self::text($c['product'] ?? '') ?: $clinic;

        return [
            'product' => $product,
            'tagline' => self::tagline($c['tagline'] ?? null, $vendor),
            'vendor' => $vendor,
            'clinic_name' => $clinic,
            'clinic_short' => self::text($c['clinic_short'] ?? '') ?: $clinic,
            'logo_url' => $logo = self::publicUrl($c['logo_path'] ?? ''),
            // Fondo oscuro (barra lateral / panel del login): el suyo, o el claro si no hay.
            'logo_dark_url' => self::publicUrl($c['logo_dark_path'] ?? '') ?? $logo,
            // Correos: PNG (los clientes de correo no muestran SVG), o el claro si no hay.
            'logo_email_url' => self::publicUrl($c['logo_email_path'] ?? '') ?? $logo,
            'logo_mark_url' => self::publicUrl($c['logo_mark_path'] ?? ''),
            'favicon_url' => self::publicUrl($c['favicon_path'] ?? '') ?? self::faviconDataUri($product, $primary),
            ...self::loginTexts($c),
            'color_primary' => $primary,
            'color_primary_hover' => $primary === self::FALLBACK_PRIMARY ? self::FALLBACK_PRIMARY_HOVER : self::mix($primary, '#000000', 0.15),
            'primary_foreground' => self::foregroundOn($primary),
            'color_nav' => $nav,
            'color_nav_2' => $nav === self::FALLBACK_NAV ? self::FALLBACK_NAV_2 : self::mix($nav, self::WHITE, 0.08),
            'color_accent' => self::hex($c['color_accent'] ?? null, $primary),
            'legal_footer' => self::text($c['legal_footer'] ?? ''),
            'tax_id' => self::text($c['tax_id'] ?? ''),
            'contact_phone' => self::text($c['contact_phone'] ?? ''),
            'contact_email' => self::text($c['contact_email'] ?? ''),
            'address' => self::text($c['address'] ?? ''),
            'legal_name' => self::text($c['legal_name'] ?? ''),
            'schedule' => self::text($c['schedule'] ?? ''),
            'website' => self::text($c['website'] ?? ''),
            'document_place' => self::text($c['document_place'] ?? ''),
            'sanitary_license' => self::text($c['sanitary_license'] ?? ''),
            'sanitary_responsible' => self::text($c['sanitary_responsible'] ?? ''),
            'sanitary_responsible_specialty' => self::text($c['sanitary_responsible_specialty'] ?? ''),
            'sanitary_responsible_license' => self::text($c['sanitary_responsible_license'] ?? ''),
            'sanitary_responsible_specialty_license' => self::text($c['sanitary_responsible_specialty_license'] ?? ''),
            'privacy_notice' => self::text($c['privacy_notice'] ?? ''),
            'privacy_url' => $privacyUrl = self::text($c['privacy_url'] ?? ''),
            // Aviso simplificado y sección del aviso integral sobre la transferencia a la plataforma de salud
            // del paciente (D-18; App\Support\PrivacyNotice). La clave no nombra al proveedor: la marca es neutra.
            'privacy_short_url' => self::text($c['privacy_short_url'] ?? '') ?: $privacyUrl,
            'privacy_transfer_url' => PrivacyNotice::exclieSectionUrl($privacyUrl),
            // Texto del aviso simplificado que muestra el portal de pacientes (art. 16 LFPDPPP).
            'privacy_summary' => PrivacyNotice::summary(
                self::text($c['legal_name'] ?? '') ?: $clinic,
                self::text($c['address'] ?? ''),
                self::text($c['contact_phone'] ?? ''),
            ),
            'support_email' => self::text($c['support_email'] ?? ''),
            'default_state' => self::text($c['default_state'] ?? ''),
            'default_municipality' => self::text($c['default_municipality'] ?? ''),
        ];
    }

    /** Lo que se comparte con Vue (prop `brand`): todo es público, nada sensible. */
    public static function shared(): array
    {
        return self::all();
    }

    /**
     * Nombre del centro: manda el ajuste `company_name` (Configuración > Empresa) si existe;
     * si no, el de la marca. Tolerante a una BD sin la tabla `settings` (arranque, migraciones).
     */
    public static function clinicName(): string
    {
        try {
            $fromSettings = self::text(Setting::get('company_name', ''));
        } catch (\Throwable) {
            $fromSettings = '';
        }

        return $fromSettings ?: (self::text(config('brand.clinic_name', '')) ?: self::text(config('brand.product', '')));
    }

    /** "Con tecnología de <producto> · <proveedor>" o vacío si no hay proveedor. */
    public static function poweredBy(): string
    {
        $b = self::all();

        return $b['vendor'] !== '' ? "{$b['product']} · {$b['vendor']}" : '';
    }

    /**
     * Ruta en disco del /favicon.ico de la marca o null si la instalación no tiene uno.
     * BRAND_FAVICON_ICO manda; si está vacío, se usa el `favicon.ico` junto al favicon de la marca
     * (brands/<empresa>/favicon.svg → brands/<empresa>/favicon.ico), que es como se despliega el kit.
     */
    public static function faviconIcoFile(): ?string
    {
        $candidates = [config('brand.favicon_ico_path', '')];
        $favicon = self::safeRelative(config('brand.favicon_path', ''));
        if ($favicon !== null && str_contains($favicon, '/')) {
            $candidates[] = dirname($favicon).'/favicon.ico';
        }

        foreach ($candidates as $candidate) {
            $rel = self::safeRelative($candidate);
            if ($rel !== null && str_ends_with(strtolower($rel), '.ico') && is_file(public_path($rel))) {
                return public_path($rel);
            }
        }

        return null;
    }

    /** Ruta en disco del logotipo de marca (para dompdf) o null si no hay imagen. */
    public static function logoFile(): ?string
    {
        $rel = self::safeRelative(config('brand.logo_path', ''));

        return $rel !== null && is_file(public_path($rel)) ? public_path($rel) : null;
    }

    /** Variables CSS que el layout raíz inyecta sobre los tokens de resources/css/app.css. */
    public static function cssVariables(): array
    {
        $b = self::all();

        return [
            '--primary-token' => $b['color_primary'],
            '--primary-hover' => $b['color_primary_hover'],
            '--primary-foreground' => $b['primary_foreground'],
            '--nav' => $b['color_nav'],
            '--nav-2' => $b['color_nav_2'],
            // Acento opcional de la marca; hoy ningún componente lo usa (queda disponible).
            '--accent-brand' => $b['color_accent'],
        ];
    }

    /** Declaración CSS lista para un <style>. Los valores son hex validados (sin inyección). */
    public static function cssDeclarations(): string
    {
        $pairs = [];
        foreach (self::cssVariables() as $var => $value) {
            $pairs[] = "{$var}:{$value}";
        }

        // `html:root` gana en especificidad a `:root` de app.css aunque Vite inyecte después.
        return 'html:root{'.implode(';', $pairs).'}';
    }

    // ── Color ─────────────────────────────────────────────────────────────────────

    /** Texto legible sobre un fondo: blanco si alcanza el mínimo, si no slate-900. */
    public static function foregroundOn(string $background): string
    {
        return self::contrast(self::WHITE, $background) >= self::MIN_CONTRAST_WHITE_ON_PRIMARY
            ? self::WHITE
            : self::SLATE_900;
    }

    /** Razón de contraste WCAG 2.x entre dos colores hex. */
    public static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** Normaliza un hex (#rgb o #rrggbb) a #rrggbb en minúsculas; si es inválido, el respaldo. */
    public static function hex(mixed $value, string $fallback): string
    {
        $v = strtolower(trim((string) $value));
        if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $v, $m)) {
            return "#{$m[1]}{$m[1]}{$m[2]}{$m[2]}{$m[3]}{$m[3]}";
        }

        return preg_match('/^#[0-9a-f]{6}$/', $v) ? $v : $fallback;
    }

    /**
     * La barra lateral pinta texto claro (blanco / slate-300). Si la marca trae un color claro,
     * se oscurece hacia negro hasta que el texto del menú alcance AA (4.5:1).
     */
    private static function darkEnoughForNav(string $nav): string
    {
        for ($t = 0.0; $t <= 1.0; $t += 0.05) {
            $candidate = self::mix($nav, '#000000', $t);
            if (self::contrast(self::NAV_TEXT, $candidate) >= self::MIN_CONTRAST_NAV) {
                return $candidate;
            }
        }

        return self::FALLBACK_NAV;
    }

    private static function luminance(string $hex): float
    {
        [$r, $g, $b] = self::rgb($hex);
        $lin = function (int $c): float {
            $s = $c / 255;

            return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);
    }

    /** Mezcla lineal $a → $b en proporción $t (0 = $a, 1 = $b). */
    private static function mix(string $a, string $b, float $t): string
    {
        $ca = self::rgb($a);
        $cb = self::rgb($b);
        $out = [];
        foreach ([0, 1, 2] as $i) {
            $out[] = (int) round($ca[$i] + ($cb[$i] - $ca[$i]) * max(0.0, min(1.0, $t)));
        }

        return sprintf('#%02x%02x%02x', ...$out);
    }

    /** @return array{0:int,1:int,2:int} */
    private static function rgb(string $hex): array
    {
        $h = self::hex($hex, '#000000');

        return [hexdec(substr($h, 1, 2)), hexdec(substr($h, 3, 2)), hexdec(substr($h, 5, 2))];
    }

    // ── Textos e imágenes ────────────────────────────────────────────────────────

    private static function text(mixed $value): string
    {
        return trim((string) $value);
    }

    /**
     * Texto del panel de bienvenida del login: el de BRAND_LOGIN_* o, campo por campo, el del giro de
     * la instancia. Un centro de hemodiálisis no habla de «centro de imagen» ni de «worklist DICOM».
     *
     * @return array{login_headline: string, login_intro: string, login_features: list<string>}
     */
    private static function loginTexts(array $c): array
    {
        $default = self::LOGIN_TEXTS[config('features.hemodialisis') ? 'hemodialisis' : 'imagen'];

        return [
            'login_headline' => self::text($c['login_headline'] ?? '') ?: $default['headline'],
            'login_intro' => self::text($c['login_intro'] ?? '') ?: $default['intro'],
            'login_features' => self::list($c['login_features'] ?? '') ?: $default['features'],
        ];
    }

    /** Lista de textos separados por «|» (viñetas), sin vacíos. */
    private static function list(mixed $value): array
    {
        return array_values(array_filter(array_map('trim', explode('|', self::text($value))), 'strlen'));
    }

    /** Lema por defecto: "RIS-PACS de <proveedor>", o "RIS-PACS" si no hay proveedor. */
    private static function tagline(mixed $configured, string $vendor): string
    {
        $t = self::text($configured);
        if ($t !== '') {
            return $t;
        }

        return $vendor !== '' ? "RIS-PACS de {$vendor}" : 'RIS-PACS';
    }

    /** Ruta relativa a public/ saneada (sin "..", sin esquema) o null. */
    private static function safeRelative(mixed $path): ?string
    {
        $p = ltrim(self::text($path), '/');
        if ($p === '' || str_contains($p, '..') || str_contains($p, '://')) {
            return null;
        }

        return $p;
    }

    private static function publicUrl(mixed $path): ?string
    {
        $rel = self::safeRelative($path);

        return $rel !== null && is_file(public_path($rel)) ? asset($rel) : null;
    }

    /** Favicon tipográfico (inicial del producto sobre el primario), sin archivo de imagen. */
    private static function faviconDataUri(string $product, string $primary): string
    {
        $initial = htmlspecialchars(mb_strtoupper(mb_substr($product, 0, 1)) ?: 'R', ENT_XML1);
        $fg = self::foregroundOn($primary);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
            ."<rect width=\"64\" height=\"64\" rx=\"14\" fill=\"{$primary}\"/>"
            ."<text x=\"32\" y=\"44\" font-family=\"Helvetica,Arial,sans-serif\" font-size=\"36\" font-weight=\"700\" text-anchor=\"middle\" fill=\"{$fg}\">{$initial}</text>"
            .'</svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
