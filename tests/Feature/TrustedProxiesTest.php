<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * nginx es el borde y habla con PHP-FPM por FastCGI: las cabeceras X-Forwarded-* que llegan de internet las
 * escribió el cliente. Solo se confía en un proxy de la misma máquina (config/trustedproxy.php).
 */
class TrustedProxiesTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_IP = '203.0.113.10';

    private function makeUser(string $username): User
    {
        return User::create(['name' => 'Usuario '.$username, 'username' => $username, 'email' => $username.'@test.local',
            'password' => bcrypt('password'), 'role' => UserRole::RECEPCION->value, 'active' => true]);
    }

    private function attemptVia(string $remoteAddr, string $forwardedFor, string $password)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $remoteAddr])
            ->withHeader('X-Forwarded-For', $forwardedFor)
            ->post('/login', ['login' => 'recepcion1', 'password' => $password]);
    }

    public function test_un_x_forwarded_for_inventado_no_salta_el_limitador_del_login(): void
    {
        $this->makeUser('recepcion1');

        foreach (range(1, 6) as $i) {
            $this->attemptVia(self::CLIENT_IP, "192.0.2.{$i}", 'equivocada');
        }

        $this->attemptVia(self::CLIENT_IP, '192.0.2.99', 'password')->assertStatus(429);
    }

    public function test_detras_de_un_proxy_local_cuenta_la_ip_del_cliente(): void
    {
        $this->makeUser('recepcion1');

        foreach (range(1, 6) as $ignored) {
            $this->attemptVia('127.0.0.1', '192.0.2.1', 'equivocada');
        }

        $this->attemptVia('127.0.0.1', '192.0.2.1', 'password')->assertStatus(429);
        $this->attemptVia('127.0.0.1', '192.0.2.2', 'password')->assertRedirect('/dashboard');
    }

    public function test_un_x_forwarded_host_inventado_no_cambia_el_host(): void
    {
        config(['portal.host' => 'resultados.test']);
        $this->withoutVite();

        // Si el host falso valiera, el login del personal daría 404 como en el host del portal.
        $this->withServerVariables(['REMOTE_ADDR' => self::CLIENT_IP])
            ->withHeader('X-Forwarded-Host', 'resultados.test')
            ->get('http://sistema.test/login')
            ->assertOk();

        $this->withServerVariables(['REMOTE_ADDR' => self::CLIENT_IP])
            ->get('http://resultados.test/login')
            ->assertNotFound();
    }
}
