<?php

namespace Tests\Feature\Seguridad;

use App\Domain\Ldap\DirectoryClient;
use App\Domain\Ldap\DirectoryEntry;
use App\Domain\Ldap\DirectoryUserSync;
use App\Enums\UserRole;
use App\Models\LdapGroupMapping;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDirectoryClient;
use Tests\TestCase;

/**
 * Revisión de seguridad 2.0, I1, I2 e I3 (la versión de la revisión, en la rama seguridad/revision-2-0, pasaba
 * mientras el defecto existía; esta afirma el comportamiento seguro). Datos y contraseñas ficticios.
 */
class LdapAccesoTest extends TestCase
{
    use RefreshDatabase;

    private const TEC = 'cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test';

    private FakeDirectoryClient $dir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ldap.enabled' => true]);
        // El directorio de la revisión: con `attacker` no encuentra lo tecleado (como AD u OpenLDAP con
        // «betó.tecnico»), y con `disabledGuid` devuelve la entrada deshabilitada con ese GUID.
        $this->dir = new class extends FakeDirectoryClient
        {
            public bool $attacker = false;

            public ?string $disabledGuid = null;

            public function findUser(string $username): ?DirectoryEntry
            {
                if ($this->attacker) {
                    return null;
                }
                $entry = parent::findUser($username);
                if ($entry && $this->disabledGuid !== null) {
                    return new DirectoryEntry($entry->dn, $this->disabledGuid, $entry->username, $entry->name, $entry->email, $entry->groups, true);
                }

                return $entry;
            }
        };
        $this->app->instance(DirectoryClient::class, $this->dir);
        LdapGroupMapping::create(['group' => self::TEC, 'role' => UserRole::TECNICO->value, 'priority' => 100]);
        $this->dir->add('beto.tecnico', 'Clave-Dir-1', [self::TEC]);
    }

    private function login(string $login, string $password, string $ip = '10.0.0.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/login', ['login' => $login, 'password' => $password]);
    }

    private function binds(): int
    {
        return count(array_filter($this->dir->calls, fn ($c) => str_starts_with($c, 'bind:')));
    }

    public function test_i1_un_intento_ajeno_sin_contrasena_no_desactiva_la_cuenta_ni_corta_su_sesion(): void
    {
        $this->login('beto.tecnico', 'Clave-Dir-1')->assertRedirect();
        $victim = User::where('username', 'beto.tecnico')->sole();
        auth()->guard('web')->logout();

        // El escenario de la revisión: el directorio no encuentra lo tecleado.
        $this->dir->attacker = true;
        $this->login('beto.tecnico', 'cualquiera', '203.0.113.9')->assertSessionHasErrors('login');
        // Variante: el directorio devuelve una entrada deshabilitada de OTRA persona (otro GUID).
        $this->dir->attacker = false;
        $this->dir->disabledGuid = 'guid-otra-persona';
        $this->login('beto.tecnico', 'cualquiera', '203.0.113.10')->assertSessionHasErrors('login');

        $victim->refresh();
        $this->assertTrue((bool) $victim->active, 'La cuenta sigue activa.');
        $this->assertNull($victim->directory_disabled_at);
        $this->actingAs($victim)->get('/dashboard')->assertOk();
        $this->assertDatabaseMissing('audit_log', ['action' => 'USER_DIRECTORY_DISABLED']);
    }

    public function test_i1_la_baja_real_del_directorio_si_se_aplica_al_entrar(): void
    {
        $this->login('beto.tecnico', 'Clave-Dir-1')->assertRedirect();
        auth()->guard('web')->logout();
        // AD la deshabilita: misma persona (mismo GUID). Esa sí se aplica en el acceso.
        $this->dir->disabledGuid = 'guid-beto.tecnico';
        $this->login('beto.tecnico', 'Clave-Dir-1')->assertSessionHasErrors('login');
        $this->assertFalse((bool) User::where('username', 'beto.tecnico')->sole()->active);
    }

    public function test_i1_solo_la_cuenta_con_el_usuario_exacto_cuenta_como_conocida(): void
    {
        $this->login('beto.tecnico', 'Clave-Dir-1')->assertRedirect();
        // En MySQL con utf8mb4_unicode_ci la consulta trae a «beto.tecnico» con cualquiera de estas variantes; la
        // comparación final en PHP no las acepta (en SQLite la consulta ya no las trae).
        foreach (['betó.tecnico', 'BETO.TECNICO', 'ｂｅｔｏ.tecnico', 'beto.tecnico '] as $variant) {
            $this->assertNull(DirectoryUserSync::exactDirectoryAccount($variant), $variant);
        }
        $this->assertNotNull(DirectoryUserSync::exactDirectoryAccount('beto.tecnico'));
    }

    public function test_i2_tres_fallos_por_cuenta_desde_cualquier_ip_dejan_de_consultar_al_directorio(): void
    {
        // Tres contraseñas malas desde tres IP y con tres formas de escribir el usuario: el mismo contador.
        $this->login('beto.tecnico', 'mala-1', '10.0.0.1')->assertSessionHasErrors('login');
        $this->login('BETO.TECNICO', 'mala-2', '10.0.0.2')->assertSessionHasErrors('login');
        $this->login('ｂｅｔｏ.tecnico', 'mala-3', '10.0.0.3')->assertSessionHasErrors('login');
        $binds = $this->binds();

        // El cuarto, desde otra IP y aun con la contraseña buena, ya no llega al directorio (no suma en AD).
        $this->login('beto.tecnico', 'Clave-Dir-1', '10.0.0.4')->assertSessionHasErrors('login');
        $this->login('betó.tecnico', 'mala-4', '10.0.0.5')->assertSessionHasErrors('login');
        $this->assertSame($binds, $this->binds());
        $this->assertGuest();
        $this->assertDatabaseHas('audit_log', ['action' => 'LOGIN_LDAP_THROTTLED']);

        // Pasada la ventana vuelve a entrar, y un acceso correcto reinicia el contador.
        $this->travel(16)->minutes();
        $this->login('beto.tecnico', 'Clave-Dir-1', '10.0.0.6')->assertRedirect();
        auth()->guard('web')->logout();
        $this->login('beto.tecnico', 'mala-5', '10.0.0.7')->assertSessionHasErrors('login');
        $this->login('beto.tecnico', 'Clave-Dir-1', '10.0.0.8')->assertRedirect();
    }

    public function test_i3_un_grupo_con_el_mismo_nombre_en_otra_ou_no_da_el_rol(): void
    {
        // El escenario de la revisión: mapeo por nombre «Administradores» (de antes) y un grupo homónimo en otra OU.
        LdapGroupMapping::create(['group' => 'Administradores', 'role' => UserRole::ADMIN->value, 'priority' => 1]);
        $this->dir->add('intruso', 'Clave-Dir-9', ['CN=Administradores,OU=Cafeteria,DC=ejemplo,DC=test']);
        $this->login('intruso', 'Clave-Dir-9')->assertSessionHasErrors('login');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['username' => 'intruso']);

        // Con el DN completo: solo el grupo de esa OU.
        LdapGroupMapping::create(['group' => 'cn=Administradores,ou=Sistemas,dc=ejemplo,dc=test', 'role' => UserRole::ADMIN->value, 'priority' => 1]);
        $this->login('intruso', 'Clave-Dir-9', '10.0.0.2')->assertSessionHasErrors('login');
        $this->dir->add('jefa.sistemas', 'Clave-Dir-8', ['CN=Administradores, OU=Sistemas,DC=Ejemplo,DC=Test']);
        $this->login('jefa.sistemas', 'Clave-Dir-8', '10.0.0.3')->assertRedirect();
        $this->assertSame(UserRole::ADMIN, User::where('username', 'jefa.sistemas')->sole()->role);
    }

    public function test_i3_la_pantalla_exige_dn_completo_y_senala_los_mapeos_viejos(): void
    {
        LdapGroupMapping::create(['group' => 'Administradores', 'role' => UserRole::ADMIN->value, 'priority' => 1]);
        $admin = User::create(['name' => 'Admin local', 'username' => 'admin1', 'password' => bcrypt('x'), 'role' => UserRole::ADMIN->value, 'active' => true]);
        $this->actingAs($admin);
        foreach (['Administradores', 'cn=Administradores', 'Rayos\\, Sala 2', 'cn=x,,dc=y', 'cn=x,ou'] as $bad) {
            $this->post('/configuracion/directorio/mapeos', ['group' => $bad, 'role' => UserRole::TECNICO->value, 'priority' => 5])
                ->assertSessionHasErrors('group');
        }
        $this->post('/configuracion/directorio/mapeos', ['group' => 'cn=Rayos\\, Sala 2,ou=grupos,dc=ejemplo,dc=test', 'role' => UserRole::TECNICO->value, 'priority' => 5])
            ->assertSessionHasNoErrors();
        $this->get('/configuracion/directorio')->assertInertia(fn ($p) => $p
            ->where('mappings.0.group', 'Administradores')->where('mappings.0.applies', false));
    }
}
