<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Hallazgo m-2 del beta: las páginas de error eran las de Laravel («404 | Not Found», en inglés y sin
 * marca). Ahora llevan la marca de la instancia, texto en español de usted, un botón de regreso (al
 * portal en su host) y nunca el detalle interno del error.
 */
class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['app.debug' => false, 'brand.clinic_name' => 'Clínica de Prueba', 'brand.contact_phone' => '(614) 000 0000']);
    }

    public function test_404_con_marca_y_en_espanol(): void
    {
        $this->get('/esta-ruta-no-existe')
            ->assertNotFound()
            ->assertSee('No encontramos esta página')
            ->assertSee('Clínica de Prueba')
            ->assertSee('(614) 000 0000')
            ->assertSee('Ir al inicio')
            ->assertSee('noindex', false)
            ->assertDontSee('Not Found');
    }

    public function test_404_en_el_host_del_portal_regresa_al_portal(): void
    {
        config(['portal.url' => 'https://resultados.centro.test', 'portal.host' => 'resultados.centro.test']);

        $this->get('https://resultados.centro.test/r/enlace-mal-escrito')
            ->assertNotFound()
            ->assertSee('Ir al portal de resultados')
            ->assertSee('https://resultados.centro.test/resultados', false)
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
    }

    public function test_500_no_muestra_el_detalle_del_error(): void
    {
        Route::get('/prueba-error-interno', fn () => throw new \RuntimeException('SQLSTATE secreto /opt/<instancia>'));

        $this->get('/prueba-error-interno')
            ->assertStatus(500)
            ->assertSee('Algo salió mal')
            ->assertSee('Clínica de Prueba')
            ->assertDontSee('SQLSTATE')
            ->assertDontSee('/opt/<instancia>');
    }

    public function test_las_paginas_de_error_llevan_las_cabeceras_de_seguridad(): void
    {
        $response = $this->get('https://localhost/no-existe-tampoco')->assertNotFound();

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertStringContainsString("script-src 'self'", (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_cada_codigo_tiene_su_texto(): void
    {
        $esperado = [
            401 => 'Inicie sesión para continuar',
            403 => 'No tiene acceso a esta página',
            419 => 'La página expiró',
            429 => 'Demasiados intentos',
            503 => 'Estamos en mantenimiento',
        ];

        foreach ($esperado as $code => $texto) {
            $html = view("errors.{$code}", ['exception' => new HttpException($code)])->render();
            $this->assertStringContainsString($texto, $html, "errors.{$code}");
            $this->assertStringContainsString("Error {$code}", $html, "errors.{$code}");
            $this->assertStringContainsString('Clínica de Prueba', $html, "errors.{$code}");
        }

        // Los códigos sin vista propia caen al genérico 4xx con su número.
        Route::get('/prueba-410', fn () => abort(410));
        $this->get('/prueba-410')->assertStatus(410)->assertSee('Error 410')->assertSee('No pudimos atender la solicitud');
    }
}
