<?php

namespace Tests\Feature;

use App\Support\ContentSecurityPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Cabeceras de seguridad globales (M-010). Blinda el middleware `SecurityHeaders`
 * y que no pise las cabeceras más estrictas del portal del paciente (`portal.secure`).
 * M-4 del beta: Content-Security-Policy con nonce en todo documento HTML, configurable y
 * estricta por defecto, sin tocar JSON, PDF ni la política propia del visor OHIF.
 */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_login_sirve_las_cabeceras_de_seguridad(): void
    {
        $response = $this->get('https://localhost/login');

        $response->assertOk();
        $response->assertHeader('Strict-Transport-Security', 'max-age=31536000');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeaderMissing('X-Powered-By');
    }

    public function test_hsts_no_sale_por_http(): void
    {
        $this->get('http://localhost/login')
            ->assertOk()
            ->assertHeaderMissing('Strict-Transport-Security')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_portal_conserva_su_referrer_policy(): void
    {
        $this->get('https://localhost/resultados')
            ->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    private function csp($response): string
    {
        return (string) $response->headers->get('Content-Security-Policy');
    }

    /** Fuentes de una directiva de la CSP. */
    private function directive(string $csp, string $name): array
    {
        foreach (explode(';', $csp) as $part) {
            $tokens = preg_split('/\s+/', trim($part));
            if ($tokens[0] === $name) {
                return array_slice($tokens, 1);
            }
        }

        return [];
    }

    public function test_cada_cabecera_sale_una_sola_vez_y_permissions_policy_deja_el_microfono(): void
    {
        $response = $this->get('https://localhost/login')->assertOk();

        foreach (['Strict-Transport-Security', 'X-Content-Type-Options', 'X-Frame-Options', 'Referrer-Policy', 'Content-Security-Policy', 'Permissions-Policy'] as $name) {
            $this->assertCount(1, $response->headers->all(strtolower($name)), "{$name} duplicada");
        }
        $policy = (string) $response->headers->get('Permissions-Policy');
        $this->assertStringContainsString('microphone=(self)', $policy, 'el dictado necesita el micrófono');
        // Matriz 2, renglones 41 y 58: la cámara solo para el propio origen (lector de códigos), nunca para terceros.
        $this->assertStringContainsString('camera=(self)', $policy);
        $this->assertStringContainsString('geolocation=()', $policy);
    }

    public function test_la_csp_de_la_app_es_estricta_y_lleva_el_nonce_de_la_peticion(): void
    {
        $response = $this->get('https://localhost/login')->assertOk();
        $csp = $this->csp($response);

        $scripts = $this->directive($csp, 'script-src');
        $this->assertContains("'self'", $scripts);
        $this->assertNotContains("'unsafe-inline'", $scripts);
        $this->assertNotContains("'unsafe-eval'", $scripts);
        $this->assertSame(["'none'"], $this->directive($csp, 'object-src'));
        $this->assertSame(["'self'"], $this->directive($csp, 'base-uri'));
        $this->assertSame(["'self'"], $this->directive($csp, 'frame-ancestors'));
        $this->assertSame(["'self'"], $this->directive($csp, 'connect-src'), 'dictado y DICOMweb van al propio origen');
        $this->assertSame(["'self'", 'blob:'], $this->directive($csp, 'media-src'), 'reproducir el audio del dictado');
        $this->assertStringNotContainsString('http', $csp, 'sin orígenes de terceros');

        // El nonce de la cabecera es el mismo que llevan los <script> del documento (Ziggy y Vite).
        preg_match("/'nonce-([^']+)'/", $csp, $m);
        $this->assertNotEmpty($m[1] ?? null);
        $this->assertStringContainsString('nonce="'.$m[1].'"', $response->getContent());

        // Un nonce distinto por petición.
        $otro = $this->csp($this->get('https://localhost/login'));
        $this->assertNotSame($csp, $otro);
    }

    public function test_los_documentos_no_traen_scripts_sin_nonce_ni_manejadores_en_linea(): void
    {
        $html = $this->get('https://localhost/login')->getContent();
        preg_match_all('/<script\b[^>]*>/i', $html, $tags);
        $this->assertNotEmpty($tags[0]);
        foreach ($tags[0] as $tag) {
            if (str_contains($tag, 'type="application/json"')) {
                continue; // datos de la página de Inertia: no se ejecutan
            }
            $this->assertMatchesRegularExpression('/\bnonce="[^"]+"/', $tag, "script sin nonce: {$tag}");
        }

        // Los impresos que se abren en el navegador usan data-imprimir / data-cerrar, no onclick/onload.
        foreach (glob(resource_path('views/*.blade.php')) as $view) {
            $this->assertDoesNotMatchRegularExpression('/\son(click|load|change|submit)\s*=/i', file_get_contents($view), basename($view));
        }
    }

    public function test_la_csp_es_configurable(): void
    {
        config(['security.csp.report_only' => true]);
        $this->get('https://localhost/login')->assertOk()
            ->assertHeaderMissing('Content-Security-Policy')
            ->assertHeader('Content-Security-Policy-Report-Only');

        config(['security.csp.report_only' => false, 'security.csp.connect_src' => ['https://dictado.ejemplo.test', 'javascript:alert(1)', 'http://inseguro.test']]);
        $connect = $this->directive($this->csp($this->get('https://localhost/login')), 'connect-src');
        $this->assertSame(["'self'", 'https://dictado.ejemplo.test'], $connect, 'solo orígenes https válidos');

        config(['security.csp.enabled' => false]);
        $this->get('https://localhost/login')->assertOk()
            ->assertHeaderMissing('Content-Security-Policy')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    public function test_la_csp_no_va_en_json_ni_en_archivos(): void
    {
        Route::get('/prueba-json', fn () => response()->json(['ok' => true]));
        Route::get('/prueba-pdf', fn () => response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']));

        $this->get('https://localhost/prueba-json')->assertOk()->assertHeaderMissing('Content-Security-Policy');
        // El visor de PDF de Chrome se rompe con object-src 'none'.
        $this->get('https://localhost/prueba-pdf')->assertOk()->assertHeaderMissing('Content-Security-Policy');
    }

    public function test_la_politica_del_visor_ohif_autoriza_sus_scripts_en_linea_por_hash(): void
    {
        $html = '<html><script>window.PUBLIC_URL = "/ohif/";</script><script src="/ohif/app.js"></script><script> </script></html>';
        $csp = ContentSecurityPolicy::forOhif($html);

        $scripts = $this->directive($csp, 'script-src');
        $hash = "'sha256-".base64_encode(hash('sha256', 'window.PUBLIC_URL = "/ohif/";', true))."'";
        $this->assertContains($hash, $scripts);
        $this->assertCount(1, array_filter($scripts, fn ($s) => str_starts_with($s, "'sha256-")), 'solo los scripts en línea con contenido');
        $this->assertContains("'wasm-unsafe-eval'", $scripts, 'códecs WebAssembly');
        $this->assertContains("'unsafe-eval'", $scripts, 'ndarray y Emscripten compilan funciones');
        $this->assertNotContains("'unsafe-inline'", $scripts);
        $this->assertContains('blob:', $this->directive($csp, 'worker-src'));
        $this->assertStringNotContainsString('googleapis', $csp);

        config(['security.csp.ohif_unsafe_eval' => false]);
        $this->assertNotContains("'unsafe-eval'", $this->directive(ContentSecurityPolicy::forOhif($html), 'script-src'));
    }

    public function test_el_index_real_del_visor_queda_cubierto_por_su_politica(): void
    {
        $index = public_path('ohif/index.html');
        if (! is_file($index)) {
            $this->markTestSkipped('Sin public/ohif en esta copia.');
        }

        $html = (string) file_get_contents($index);
        $csp = ContentSecurityPolicy::forOhif($html);
        preg_match_all('#<script\b(?![^>]*\bsrc\s*=)[^>]*>(.*?)</script>#is', $html, $m);
        foreach (array_filter($m[1], fn ($b) => trim($b) !== '') as $body) {
            $this->assertStringContainsString(base64_encode(hash('sha256', $body, true)), $csp);
        }
    }

    public function test_los_botones_de_los_impresos_llevan_el_nonce_de_la_peticion(): void
    {
        \Illuminate\Support\Facades\Vite::useCspNonce('nonce-de-prueba');

        $html = view('impresos.acciones-web')->render();

        $this->assertStringContainsString('<script nonce="nonce-de-prueba">', $html);
        $this->assertStringContainsString('window.print()', $html);
        // MF-05: nunca imprime solo al cargar.
        $this->assertStringNotContainsString("addEventListener('load'", $html);
    }
}
