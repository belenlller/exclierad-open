<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ResultToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\TestCase;

/**
 * Cabeceras del portal (noindex, no-store, no-referrer) en TODAS sus rutas, y el host
 * resultados.<dominio> que sirve solo el portal. Los enlaces emitidos desde el sistema interno
 * apuntan al host del portal.
 */
class ResultPortalHostTest extends TestCase
{
    use BuildsPortalFixtures;
    use RefreshDatabase;

    private const PORTAL = 'https://resultados.centro.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpPortalFixtures();
        config(['portal.url' => self::PORTAL, 'portal.host' => 'resultados.centro.test']);
    }

    private function assertPortalHeaders($response, string $what): void
    {
        $this->assertStringContainsString('noindex', (string) $response->headers->get('X-Robots-Tag'), "{$what}: X-Robots-Tag");
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), "{$what}: Cache-Control");
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'), "{$what}: Referrer-Policy");
    }

    public function test_todas_las_rutas_del_portal_llevan_noindex_no_store_y_no_referrer(): void
    {
        $study = $this->study($this->patient());
        $this->approvedReport($study);
        $token = ResultToken::issueFor($study);

        $this->assertPortalHeaders($this->get('/resultados'), 'portada');
        $this->assertPortalHeaders($this->get('/resultados/bloqueado'), 'bloqueado');
        $this->assertPortalHeaders($this->get('/resultados/ver/'.$token->plainToken()), 'abrir enlace');
        $this->assertPortalHeaders($this->get('/resultados/verificar'), 'verificar');
        $this->assertPortalHeaders($this->post('/resultados/verificar', ['birth_date' => '1985-04-12']), '2º factor');
        $this->assertPortalHeaders($this->get('/resultados/dashboard'), 'resultado');
        $this->assertPortalHeaders($this->get('/resultados/estudio/'.$study->id), 'resultado por id');
        $this->assertPortalHeaders($this->get('/resultados/pdf/'.$study->id), 'PDF');
        $this->assertPortalHeaders($this->get('/pacs/ver?t=x'), 'validador del visor');
        $this->assertPortalHeaders($this->get('/portal/login'), 'login de cuenta');
        $this->assertPortalHeaders($this->post('/resultados/logout'), 'salir');

        // Las páginas Vue del portal también declaran <meta name="robots" content="noindex">.
        foreach (['ResultPortal', 'ResultPortalVerify', 'ResultPortalLocked', 'ResultPortalDashboard', 'PortalHome', 'PortalLogin', 'PortalClaim'] as $page) {
            $this->assertStringContainsString('name="robots" content="noindex', file_get_contents(resource_path("js/Pages/{$page}.vue")), $page);
        }
    }

    public function test_el_host_de_resultados_sirve_solo_el_portal(): void
    {
        $host = self::PORTAL;

        $this->get("{$host}/resultados")->assertOk();
        $this->get("{$host}/portal/login")->assertOk();
        $this->get("{$host}/")->assertRedirect('/resultados');

        foreach (['/login', '/main', '/patients', '/catalogs', '/dashboard', '/studies/1/enlaces', '/forgot-password'] as $path) {
            $this->get($host.$path)->assertNotFound();
        }
        $this->post("{$host}/login", ['email' => 'x@y.z', 'password' => 'x'])->assertNotFound();

        // Lo que sale por ese host lleva las cabeceras del portal aunque la ruta no las ponga.
        $this->assertPortalHeaders($this->get("{$host}/"), 'raíz del portal');

        // En el host interno todo sigue igual.
        $this->get('https://sistema.centro.test/login')->assertOk();
    }

    public function test_los_enlaces_del_sistema_interno_apuntan_al_host_del_portal(): void
    {
        $study = $this->study($this->patient());
        $this->approvedReport($study);

        $this->actingAs($this->staff(UserRole::RECEPCION))
            ->getJson('https://sistema.centro.test/studies/'.$study->id.'/result-link')
            ->assertOk()
            ->assertJsonPath('url', fn ($url) => str_starts_with($url, self::PORTAL.'/resultados/ver/'));

        $this->assertStringStartsWith(self::PORTAL.'/resultados/ver/', ResultToken::issueFor($study)->url());
    }
}
