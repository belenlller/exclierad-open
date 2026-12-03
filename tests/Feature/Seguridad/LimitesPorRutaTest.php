<?php

namespace Tests\Feature\Seguridad;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cada `throttle:N,M` lleva su propio prefijo. Sin él, Laravel usa una sola llave por usuario (o por dominio e IP
 * sin sesión) para todos los límites sin nombre, y cada ruta compara ese contador común contra su propio máximo:
 * consultar el estado del demo unas cuantas veces dejaba sin recuperar la contraseña a toda la IP.
 */
class LimitesPorRutaTest extends TestCase
{
    use RefreshDatabase;

    public function test_ningun_limite_de_las_rutas_va_sin_prefijo(): void
    {
        $sinPrefijo = [];
        foreach (glob(base_path('routes/*.php')) as $file) {
            foreach (file($file) as $n => $line) {
                if (preg_match('/^\s*(\/\/|\*)/', $line) === 1) {
                    continue;
                }
                if (preg_match("/throttle:\d+,\d+'/", $line) === 1) {
                    $sinPrefijo[] = basename($file).':'.($n + 1);
                }
            }
        }

        $this->assertSame([], $sinPrefijo);
    }

    public function test_los_prefijos_no_se_repiten_entre_rutas(): void
    {
        $vistos = [];
        foreach (glob(base_path('routes/*.php')) as $file) {
            preg_match_all("/throttle:\d+,\d+,([a-z0-9-]+)'/", (string) file_get_contents($file), $m);
            foreach ($m[1] as $prefijo) {
                $vistos[$prefijo] = ($vistos[$prefijo] ?? 0) + 1;
            }
        }

        $this->assertSame([], array_keys(array_filter($vistos, fn (int $veces) => $veces > 1)));
    }

    public function test_usar_una_ruta_no_gasta_el_limite_de_otra(): void
    {
        // Seis consultas al estado del demo (máximo 60 por minuto) desde la misma IP y sin sesión…
        for ($i = 0; $i < 6; $i++) {
            $this->get('/demo/estado');
        }

        // …no agotan los 6 por minuto de «Olvidé mi contraseña».
        $this->post('/forgot-password', ['email' => 'nadie@example.test'])->assertStatus(302);
        $this->assertNotSame(429, $this->post('/forgot-password', ['email' => 'nadie@example.test'])->getStatusCode());
    }
}
