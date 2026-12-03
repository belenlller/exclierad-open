<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * «Crear mi cuenta» tiene su propio límite de peticiones (revisión del 28-nov-2026).
 *
 * Desde la primera vuelta manda un correo con código y no tenía límite. Lleva el suyo, con prefijo
 * propio (Seguridad\LimitesPorRutaTest), para que no comparta contador con las demás rutas del portal.
 * Los intentos de la fecha de nacimiento ya se contaban en el enlace en esta rama
 * (ResultPortalAccessTest::test_cinco_fallos_bloquean_el_token_aunque_se_reabra_el_enlace).
 */
class PortalLimiteCrearCuentaTest extends TestCase
{
    use RefreshDatabase;

    public function test_crear_mi_cuenta_tiene_su_propio_limite(): void
    {
        Cache::flush();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.42']);

        foreach (range(1, 5) as $ignorado) {
            $this->assertNotSame(429, $this->post('/portal/crear-cuenta', ['email' => 'nadie@ejemplo.test'])->getStatusCode());
        }
        $this->post('/portal/crear-cuenta', ['email' => 'nadie@ejemplo.test'])->assertStatus(429);

        // Y no comparte contador con la verificación del código.
        $this->assertNotSame(429, $this->post('/portal/login/verify', ['email' => 'nadie@ejemplo.test', 'code' => '000000'])->getStatusCode());
    }
}
