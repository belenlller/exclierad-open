<?php

namespace Tests\Feature\Seguridad;

use App\Domain\Ldap\NativeLdapClient;
use App\Models\User;
use Tests\Feature\LdapLabServerTest;

/**
 * Revisión de seguridad 2.0, I1 e I2, contra el slapd de laboratorio (se omite sin LDAP_LAB_DIR, como
 * LdapLabServerTest, cuyas pruebas también corre). Datos y contraseñas solo de laboratorio.
 *
 *   tests/Fixtures/ldap/levantar-slapd.sh /tmp/ldap-lab
 *   LDAP_LAB_DIR=/tmp/ldap-lab php -d opcache.enable_cli=0 vendor/bin/phpunit --filter LdapLabSeguridadTest
 */
class LdapLabSeguridadTest extends LdapLabServerTest
{
    private function attempt(string $login, string $password, string $ip)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/login', ['login' => $login, 'password' => $password]);
    }

    public function test_lab_i1_la_variante_con_acento_no_desactiva_a_quien_si_existe(): void
    {
        $client = NativeLdapClient::fromConfig();
        $this->assertNull($client->findUser('betó.tecnico'), 'el directorio no encuentra la variante con acento');

        $this->attempt('beto.tecnico', 'Lab-Beto-2026', '10.0.0.1')->assertRedirect('/dashboard');
        auth()->guard('web')->logout();
        $this->attempt('betó.tecnico', 'cualquiera', '10.0.0.2')->assertSessionHasErrors('login');
        $this->attempt('beto.tecnico', 'cualquiera', '10.0.0.3')->assertSessionHasErrors('login');

        $beto = User::where('username', 'beto.tecnico')->sole();
        $this->assertTrue((bool) $beto->active);
        $this->assertNull($beto->directory_disabled_at);
    }

    public function test_lab_i2_tres_fallos_desde_varias_ip_y_variantes_cortan_los_binds_de_esa_cuenta(): void
    {
        foreach ([['beto.tecnico', '10.0.1.1'], ['BETO.TECNICO', '10.0.1.2'], ['ｂｅｔｏ.tecnico', '10.0.1.3']] as [$login, $ip]) {
            $this->attempt($login, 'mala', $ip)->assertSessionHasErrors('login');
        }
        // Con la contraseña buena y otra IP: ya no se consulta al directorio por esa cuenta.
        $this->attempt('beto.tecnico', 'Lab-Beto-2026', '10.0.1.4')->assertSessionHasErrors('login');
        $this->assertGuest();
        // Otra cuenta no se afecta.
        $this->attempt('ana.medica', 'Lab-Ana-2026', '10.0.1.5')->assertRedirect('/dashboard');

        $this->travel(16)->minutes();
        auth()->guard('web')->logout();
        $this->attempt('beto.tecnico', 'Lab-Beto-2026', '10.0.1.6')->assertRedirect('/dashboard');
    }
}
