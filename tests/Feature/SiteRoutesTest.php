<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Hallazgo m-10 del beta (defensivo, bajo): /up delataba el framework y un GET a una ruta que solo
 * existe por POST (/studies) respondía 405, confirmando que la ruta existe. Ahora /up dice «OK» y
 * nada más, y esos GET sin sesión se comportan como cualquier página del personal: vuelven al inicio.
 */
class SiteRoutesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_up_responde_ok_en_texto_plano_sin_huella_ni_cookies(): void
    {
        $response = $this->get('/up')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');

        $this->assertSame('OK', $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame([], $response->headers->getCookies(), 'el monitoreo no abre sesión');
        $response->assertHeaderMissing('X-Powered-By');
    }

    public function test_up_tambien_responde_en_el_host_del_portal(): void
    {
        config(['portal.url' => 'https://resultados.centro.test', 'portal.host' => 'resultados.centro.test']);

        $this->get('https://resultados.centro.test/up')->assertOk()->assertSee('OK');
    }

    public function test_get_a_una_ruta_solo_post_sin_sesion_vuelve_al_login_y_no_da_405(): void
    {
        $this->get('/studies')->assertRedirect(route('login'));
        $this->getJson('/studies')->assertNotFound()->assertHeaderMissing('Allow');
    }

    public function test_en_el_portal_vuelve_a_la_portada_de_resultados(): void
    {
        config(['portal.url' => 'https://resultados.centro.test', 'portal.host' => 'resultados.centro.test']);

        $this->get('https://resultados.centro.test/resultados/solicitar-enlace')->assertRedirect('/resultados');
    }
}
