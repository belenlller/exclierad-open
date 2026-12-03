<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Limitador del login (C-5 de la prueba de carga): 5 intentos por minuto por usuario e IP y 60 por IP.
 * Toda la oficina sale a internet por una sola IP: un cambio de turno no debe bloquear a nadie.
 */
class LoginRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const OFFICE_IP = '203.0.113.10';

    private function makeUser(string $username): User
    {
        return User::create(['name' => 'Usuario '.$username, 'username' => $username, 'email' => $username.'@test.local',
            'password' => bcrypt('password'), 'role' => UserRole::RECEPCION->value, 'active' => true]);
    }

    private function attempt(string $login, string $password, string $ip = self::OFFICE_IP)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/login', ['login' => $login, 'password' => $password]);
    }

    public function test_quince_personas_entran_en_el_mismo_minuto_desde_la_misma_ip(): void
    {
        foreach (range(1, 15) as $i) {
            $this->makeUser("persona{$i}");
        }

        foreach (range(1, 15) as $i) {
            $this->attempt("persona{$i}", 'password')->assertRedirect('/dashboard');
            $this->post('/logout');
        }

        $this->assertGuest();
    }

    public function test_el_sexto_intento_del_mismo_usuario_en_un_minuto_recibe_429(): void
    {
        $this->makeUser('recepcion1');

        foreach (range(1, 5) as $ignored) {
            $this->attempt('recepcion1', 'equivocada')->assertSessionHasErrors('login');
        }

        $this->attempt('recepcion1', 'password')->assertStatus(429);
        $this->assertGuest();
    }

    public function test_el_usuario_se_cuenta_sin_mayusculas_ni_espacios_y_tambien_por_email(): void
    {
        $user = $this->makeUser('recepcion1');

        $this->attempt('recepcion1', 'equivocada');
        $this->attempt('RECEPCION1', 'equivocada');
        $this->attempt(' Recepcion1 ', 'equivocada');
        $this->attempt('recepcion1', 'equivocada');
        $this->attempt('recepcion1', 'equivocada');
        $this->attempt('recepcion1', 'password')->assertStatus(429);

        // El campo `email` de siempre lleva su propia cuenta (otro valor de usuario).
        $this->withServerVariables(['REMOTE_ADDR' => self::OFFICE_IP])
            ->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/dashboard');
    }

    public function test_un_usuario_bloqueado_no_bloquea_a_sus_companeros_de_oficina(): void
    {
        $this->makeUser('recepcion1');
        $this->makeUser('recepcion2');

        foreach (range(1, 6) as $ignored) {
            $this->attempt('recepcion1', 'equivocada');
        }
        $this->attempt('recepcion1', 'password')->assertStatus(429);

        $this->attempt('recepcion2', 'password')->assertRedirect('/dashboard');
    }

    public function test_el_mismo_usuario_desde_otra_ip_no_queda_bloqueado(): void
    {
        $this->makeUser('recepcion1');

        foreach (range(1, 6) as $ignored) {
            $this->attempt('recepcion1', 'equivocada');
        }
        $this->attempt('recepcion1', 'password')->assertStatus(429);

        $this->attempt('recepcion1', 'password', '198.51.100.20')->assertRedirect('/dashboard');
    }

    public function test_una_ip_tiene_un_tope_de_60_intentos_por_minuto(): void
    {
        foreach (range(1, 60) as $i) {
            $this->attempt("nadie{$i}", 'equivocada')->assertSessionHasErrors('login');
        }

        $this->makeUser('recepcion1');
        $this->attempt('recepcion1', 'password')->assertStatus(429);
        // Otra IP sigue entrando.
        $this->attempt('recepcion1', 'password', '198.51.100.20')->assertRedirect('/dashboard');
    }

    public function test_el_limite_se_libera_al_pasar_el_minuto(): void
    {
        $this->makeUser('recepcion1');

        foreach (range(1, 6) as $ignored) {
            $this->attempt('recepcion1', 'equivocada');
        }
        $this->attempt('recepcion1', 'password')->assertStatus(429);

        $this->travel(61)->seconds();
        $this->attempt('recepcion1', 'password')->assertRedirect('/dashboard');
    }

    public function test_un_usuario_que_no_es_texto_no_rompe_el_limitador(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => self::OFFICE_IP])
            ->post('/login', ['login' => ['a', 'b'], 'password' => 'x'])
            ->assertSessionHasErrors('login');
    }
}
