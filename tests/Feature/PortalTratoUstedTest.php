<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Hallazgos m-4 y m-7 del beta: «Usuario ó correo» (la conjunción «o» no lleva tilde) y el portal de
 * pacientes mezclaba «tú» y «usted». El portal, sus mensajes y sus correos hablan de usted, como el
 * sitio y los PDF; el sistema interno puede tutear.
 */
class PortalTratoUstedTest extends TestCase
{
    private const PAGINAS_PORTAL = [
        'resources/js/Pages/ResultPortal.vue',
        'resources/js/Pages/ResultPortalVerify.vue',
        'resources/js/Pages/ResultPortalLocked.vue',
        'resources/js/Pages/ResultPortalDashboard.vue',
        'resources/js/Pages/PortalHome.vue',
        'resources/js/Pages/PortalLogin.vue',
        'resources/js/Pages/PortalClaim.vue',
        'resources/views/emails/portal-access-link.blade.php',
    ];

    /** Formas de tuteo que aparecían en el portal. */
    private const TUTEO = '/\b(tu|tus|te|ti|abre|ábrelo|escribe|escanea|recibiste|registraste|verás|puedes|quieres|tienes|necesitas|solicita|revisa|copia|pega|respondas|confirma|verifica|crea|guarda|entra|vuelve|presenta|acude|quedarte|cambias)\b/iu';

    private function textoVisible(string $archivo): string
    {
        $src = file_get_contents(base_path($archivo));
        // Fuera comentarios (HTML, Blade, JS) y bloques <script>: solo cuenta lo que lee el paciente,
        // más las cadenas de los <script> que se pintan (etiquetas de la bitácora).
        $src = preg_replace(['/<!--.*?-->/s', '/\{\{--.*?--\}\}/s', '#^\s*//.*$#m', '#/\*.*?\*/#s'], '', $src);

        return (string) $src;
    }

    public function test_el_portal_de_pacientes_habla_de_usted(): void
    {
        foreach (self::PAGINAS_PORTAL as $archivo) {
            preg_match_all(self::TUTEO, $this->textoVisible($archivo), $m);
            $this->assertSame([], array_values(array_unique($m[0])), "{$archivo} todavía tutea");
        }
    }

    public function test_los_mensajes_y_correos_del_portal_hablan_de_usted(): void
    {
        foreach (['app/Http/Controllers/ResultPortalController.php', 'app/Http/Controllers/PatientAccountController.php', 'app/Mail/PortalAccessLinkMail.php'] as $archivo) {
            preg_match_all("/(?:with\\('(?:error|status)',|subject\\(|subject:|Mail::raw\\()\\s*['\"]([^'\"]+)/u", file_get_contents(base_path($archivo)), $m);
            foreach ($m[1] as $mensaje) {
                $this->assertDoesNotMatchRegularExpression(self::TUTEO, $mensaje, "{$archivo}: «{$mensaje}»");
            }
        }
    }

    public function test_la_conjuncion_o_no_lleva_tilde(): void
    {
        $login = file_get_contents(resource_path('js/Pages/Auth/Login.vue'));

        $this->assertStringContainsString('Usuario o correo electrónico', $login);
        $this->assertStringNotContainsString(' ó ', $login);
    }
}
