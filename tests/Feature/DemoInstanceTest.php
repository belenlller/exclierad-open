<?php

namespace Tests\Feature;

use App\Console\Commands\Demo\DemoInstance;
use Tests\TestCase;

/**
 * Variables de un demo local de prospecto (demo:montar): la marca es 100 % del prospecto y el
 * demo queda aislado de la instalación y de los otros demos.
 */
class DemoInstanceTest extends TestCase
{
    private function paquete(): array
    {
        return ['slug' => 'clinica-prueba', 'marca' => [
            'product' => 'Clínica Prueba', 'tagline' => 'Plataforma clínica', 'vendor' => '',
            'clinic_name' => 'Clínica de Prueba "Norte"', 'clinic_short' => 'Clínica Prueba',
            'color_primary' => '#004aad', 'color_nav' => '#12263f', 'color_accent' => null,
            'contact_phone' => '614 000 0000', 'contact_email' => null, 'address' => 'Calle Ficticia 1',
        ]];
    }

    public function test_slug_valido(): void
    {
        $this->assertTrue(DemoInstance::validSlug('clinica-prueba'));
        $this->assertFalse(DemoInstance::validSlug('../config'));
        $this->assertFalse(DemoInstance::validSlug('Clinica'));
        $this->assertFalse(DemoInstance::validSlug('a--b'));
    }

    public function test_marca_del_prospecto_sin_proveedor_ni_pacs(): void
    {
        $env = (new DemoInstance('clinica-prueba'))->buildEnv($this->paquete(), ['logo' => 'brands/clinica-prueba/logo.png'], 8199);

        $this->assertSame('', $env['BRAND_VENDOR']);
        $this->assertSame('Clínica de Prueba "Norte"', $env['BRAND_CLINIC_NAME']);
        $this->assertSame('brands/clinica-prueba/logo.png', $env['BRAND_LOGO']);
        $this->assertSame('', $env['BRAND_LOGO_DARK']);
        $this->assertSame('', $env['PACS_ORTHANC_URL']);
        $this->assertSame('', $env['PACS_ORTHANC_PASSWORD']);
        $this->assertArrayNotHasKey('BRAND_LEGAL_FOOTER', $env);
    }

    public function test_demo_aislado_por_slug(): void
    {
        $env = (new DemoInstance('clinica-prueba'))->buildEnv($this->paquete(), [], 8199);

        $this->assertSame('http://127.0.0.1:8199', $env['APP_URL']);
        $this->assertSame('clinica_prueba_session', $env['SESSION_COOKIE']);
        $this->assertSame('clinica_prueba_', $env['CACHE_PREFIX']);
        $this->assertSame('clinica-prueba.demo', $env['DEMO_EMAIL_DOMAIN']);
        $this->assertSame('es_ES', $env['APP_FAKER_LOCALE']);
        $this->assertStringEndsWith('database/demos/clinica-prueba.sqlite', $env['DB_DATABASE']);
        $this->assertStringEndsWith('database/demos/clinica-prueba/storage', $env['LARAVEL_STORAGE_PATH']);
        $this->assertStringStartsWith('base64:', $env['APP_KEY']);
    }
}
