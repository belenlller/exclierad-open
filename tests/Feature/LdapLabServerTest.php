<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\LdapGroupMapping;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Prueba de verdad contra un slapd local (OpenLDAP nativo, sin Docker) con TLS, por la extensión ldap
 * de PHP y el login HTTP completo. Se activa con LDAP_LAB_DIR apuntando a la carpeta que creó
 * `tests/Fixtures/ldap/levantar-slapd.sh <carpeta>`; sin ella se omite (la suite no depende de slapd).
 *
 *   tests/Fixtures/ldap/levantar-slapd.sh /tmp/ldap-lab
 *   LDAP_LAB_DIR=/tmp/ldap-lab php -d opcache.enable_cli=0 vendor/bin/phpunit --filter LdapLabServerTest
 *
 * Personas del directorio (tests/Fixtures/ldap/semilla.ldif), todas ficticias, con contraseñas solo
 * de laboratorio: ana.medica (Lab-Ana-2026, rad-radiologos), beto.tecnico (Lab-Beto-2026,
 * rad-tecnicos), carla.inactiva (Lab-Carla-2026, desactivada), dario.singrupo (Lab-Dario-2026, solo
 * «otros») y eva.doble (Lab-Eva-2026, rad-tecnicos y rad-recepcion).
 */
class LdapLabServerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $dir = (string) getenv('LDAP_LAB_DIR');
        if ($dir === '' || ! is_readable($dir.'/ca.crt')) {
            $this->markTestSkipped('Sin directorio de laboratorio (LDAP_LAB_DIR).');
        }

        config(['ldap' => array_merge(config('ldap'), [
            'enabled' => true,
            'host' => '127.0.0.1',
            'port' => 16636,
            'encryption' => 'ldaps',
            'ca_cert' => $dir.'/ca.crt',
            'base_dn' => 'dc=ejemplo,dc=test',
            'bind_dn' => 'cn=servicio-rad,ou=servicios,dc=ejemplo,dc=test',
            'bind_password' => 'Servicio-Lab-2026',
            'user_filter' => '(&(objectClass=inetOrgPerson)(uid={username})(!(employeeType=inactivo)))',
            'username_attribute' => 'uid',
            'name_attribute' => 'cn',
            'email_attribute' => 'mail',
            'guid_attribute' => 'entryUUID',
            'group_attribute' => '',
            'group_filter' => '(&(objectClass=groupOfNames)(member={dn}))',
        ])]);

        LdapGroupMapping::create(['group' => 'cn=rad-radiologos,ou=grupos,dc=ejemplo,dc=test', 'role' => UserRole::MEDICO->value, 'priority' => 100]);
        LdapGroupMapping::create(['group' => 'cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test', 'role' => UserRole::TECNICO->value, 'priority' => 100]);
        LdapGroupMapping::create(['group' => 'cn=rad-recepcion,ou=grupos,dc=ejemplo,dc=test', 'role' => UserRole::RECEPCION->value, 'priority' => 10]);
    }

    private function login(string $login, string $password)
    {
        return $this->post('/login', ['login' => $login, 'password' => $password]);
    }

    public function test_ldaps_usuario_valido_entra_con_el_rol_de_su_grupo(): void
    {
        $this->login('ana.medica', 'Lab-Ana-2026')->assertRedirect('/dashboard');

        $ana = User::where('username', 'ana.medica')->firstOrFail();
        $this->assertAuthenticatedAs($ana);
        $this->assertSame(UserRole::MEDICO, $ana->role);
        $this->assertSame('Ana Prueba Uno', $ana->name);
        $this->assertSame('ana.medica@ejemplo.test', $ana->email);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $ana->directory_guid);
    }

    public function test_contrasena_equivocada_desactivado_y_sin_grupo_no_entran(): void
    {
        $this->login('ana.medica', 'Lab-Ana-2025')->assertSessionHasErrors('login');
        $this->login('carla.inactiva', 'Lab-Carla-2026')->assertSessionHasErrors('login');
        $this->login('dario.singrupo', 'Lab-Dario-2026')->assertSessionHasErrors('login');
        $this->login('nadie', 'Lab-Ana-2026')->assertSessionHasErrors('login');

        $this->assertGuest();
        $this->assertSame(0, User::count());
        $this->assertDatabaseHas('audit_log', ['action' => 'LOGIN_LDAP_NO_GROUP']);
    }

    public function test_filtro_escapado_no_deja_inyectar_ni_usar_comodines(): void
    {
        $this->login('*', 'Lab-Ana-2026')->assertSessionHasErrors('login');
        $this->login('ana.medica)(uid=*', 'Lab-Ana-2026')->assertSessionHasErrors('login');
        $this->login('ana*', 'Lab-Ana-2026')->assertSessionHasErrors('login');

        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    public function test_varios_grupos_dan_el_mapeo_de_menor_prioridad_y_nada_mas(): void
    {
        $this->login('eva.doble', 'Lab-Eva-2026')->assertRedirect('/dashboard');
        $this->assertSame(UserRole::RECEPCION, User::where('username', 'eva.doble')->first()->role);

        // Con un rol de recepción no administra nada.
        $this->get('/configuracion/directorio')->assertForbidden();
        $this->get('/bitacora')->assertForbidden();
    }

    public function test_starttls_tambien_autentica(): void
    {
        config(['ldap.encryption' => 'starttls', 'ldap.port' => 13389]);

        $this->login('beto.tecnico', 'Lab-Beto-2026')->assertRedirect('/dashboard');
        $this->assertSame(UserRole::TECNICO, User::where('username', 'beto.tecnico')->first()->role);
    }

    public function test_sync_contra_el_directorio_real_da_de_baja_y_de_alta(): void
    {
        // Una cuenta que existía y que el directorio ya tiene desactivada.
        $carla = User::create(['name' => 'Carla', 'username' => 'carla.inactiva', 'password' => bcrypt('x'), 'role' => UserRole::MEDICO->value, 'active' => true]);
        $carla->forceFill(['auth_source' => 'ldap'])->save();

        $this->artisan('ldap:sync', ['--import' => true])->assertSuccessful();

        $this->assertFalse($carla->fresh()->active);
        $this->assertNotNull($carla->fresh()->directory_disabled_at);
        $this->assertEqualsCanonicalizing(
            ['ana.medica', 'beto.tecnico', 'carla.inactiva', 'eva.doble'],
            User::pluck('username')->all(),
        );
        $this->assertDatabaseMissing('users', ['username' => 'dario.singrupo']);
    }
}
