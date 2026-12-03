<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Hallazgo m-3 del beta: /favicon.ico respondía 200 con 0 bytes (un archivo vacío en public/). Ahora
 * sale el .ico de la marca de cada instancia (brands/<empresa>/favicon.ico, o BRAND_FAVICON_ICO) y,
 * si la instancia no tiene uno, un 404 limpio. la instancia de hemodiálisis nunca recibe el de la instancia principal.
 */
class FaviconTest extends TestCase
{
    use RefreshDatabase;

    private const DIRS = ['brands/prueba-principal', 'brands/prueba-hemodialisis'];

    /** Icono .ico mínimo y distinto por empresa (cabecera ICONDIR + una marca de texto). */
    private function ico(string $dir, string $marca): void
    {
        File::ensureDirectoryExists(public_path($dir));
        File::put(public_path("{$dir}/favicon.ico"), "\x00\x00\x01\x00\x01\x00".$marca);
        File::put(public_path("{$dir}/favicon.svg"), '<svg xmlns="http://www.w3.org/2000/svg"/>');
    }

    protected function tearDown(): void
    {
        foreach (self::DIRS as $dir) {
            File::deleteDirectory(public_path($dir));
        }
        if (is_dir(public_path('brands')) && File::allFiles(public_path('brands')) === [] && File::directories(public_path('brands')) === []) {
            File::deleteDirectory(public_path('brands'));
        }
        parent::tearDown();
    }

    public function test_ya_no_hay_un_favicon_vacio_en_public(): void
    {
        $this->assertFileDoesNotExist(public_path('favicon.ico'));
    }

    public function test_cada_instancia_sirve_el_ico_de_su_marca(): void
    {
        $this->ico('brands/prueba-principal', 'PRINCIPAL');
        $this->ico('brands/prueba-hemodialisis', 'HEMODIALISIS');

        config(['brand.favicon_path' => 'brands/prueba-principal/favicon.svg', 'brand.favicon_ico_path' => '']);
        $principal = $this->get('/favicon.ico')->assertOk()->assertHeader('Content-Type', 'image/x-icon');
        $this->assertStringContainsString('PRINCIPAL', file_get_contents($principal->baseResponse->getFile()->getPathname()));

        config(['brand.favicon_path' => 'brands/prueba-hemodialisis/favicon.svg']);
        $mega = $this->get('/favicon.ico')->assertOk();
        $contenido = file_get_contents($mega->baseResponse->getFile()->getPathname());
        $this->assertStringContainsString('HEMODIALISIS', $contenido);
        $this->assertStringNotContainsString('PRINCIPAL', $contenido);
    }

    public function test_brand_favicon_ico_manda_sobre_el_de_la_carpeta(): void
    {
        $this->ico('brands/prueba-principal', 'PRINCIPAL');
        $this->ico('brands/prueba-hemodialisis', 'HEMODIALISIS');
        config(['brand.favicon_path' => 'brands/prueba-principal/favicon.svg', 'brand.favicon_ico_path' => 'brands/prueba-hemodialisis/favicon.ico']);

        $response = $this->get('/favicon.ico')->assertOk();
        $this->assertStringContainsString('HEMODIALISIS', file_get_contents($response->baseResponse->getFile()->getPathname()));
    }

    public function test_sin_ico_de_marca_responde_404_y_no_un_archivo_vacio(): void
    {
        config(['brand.favicon_path' => '', 'brand.favicon_ico_path' => '']);

        $this->get('/favicon.ico')->assertNotFound();
    }

    public function test_no_sirve_rutas_fuera_de_public_ni_archivos_que_no_son_ico(): void
    {
        config(['brand.favicon_path' => '', 'brand.favicon_ico_path' => '../.env']);
        $this->get('/favicon.ico')->assertNotFound();

        config(['brand.favicon_ico_path' => 'index.php']);
        $this->get('/favicon.ico')->assertNotFound();
    }

    public function test_el_favicon_no_abre_sesion_ni_deja_cookies(): void
    {
        $this->ico('brands/prueba-principal', 'PRINCIPAL');
        config(['brand.favicon_path' => 'brands/prueba-principal/favicon.svg']);

        $response = $this->get('/favicon.ico')->assertOk();
        $this->assertSame([], $response->headers->getCookies());
    }

    public function test_el_portal_tambien_sirve_el_favicon(): void
    {
        $this->ico('brands/prueba-principal', 'PRINCIPAL');
        config(['brand.favicon_path' => 'brands/prueba-principal/favicon.svg',
            'portal.url' => 'https://resultados.centro.test', 'portal.host' => 'resultados.centro.test']);

        $this->get('https://resultados.centro.test/favicon.ico')->assertOk();
    }
}
