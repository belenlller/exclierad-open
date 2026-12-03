<?php

namespace Tests\Feature;

use App\Domain\Ldap\DirectoryClient;
use App\Domain\Ldap\GroupRoleResolver;
use App\Enums\UserRole;
use App\Models\LdapGroupMapping;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Fakes\FakeDirectoryClient;
use Tests\TestCase;

/**
 * Sincronización `ldap:sync` y pantalla Configuración › Directorio LDAP (docs/LDAP.md).
 */
class LdapSyncAndAdminTest extends TestCase
{
    use RefreshDatabase;

    private FakeDirectoryClient $dir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ldap.enabled' => true, 'ldap.bind_password' => 'secreto-de-servicio-prueba']);
        $this->dir = new FakeDirectoryClient;
        $this->app->instance(DirectoryClient::class, $this->dir);
        LdapGroupMapping::create(['group' => 'cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test', 'role' => UserRole::TECNICO->value, 'priority' => 100]);
        LdapGroupMapping::create(['group' => 'cn=rad-radiologos,ou=grupos,dc=ejemplo,dc=test', 'role' => UserRole::MEDICO->value, 'priority' => 100]);
    }

    private function directoryUser(string $username, UserRole $role = UserRole::TECNICO, bool $active = true): User
    {
        $u = User::create(['name' => 'Dir '.$username, 'username' => $username, 'password' => bcrypt('x'),
            'role' => $role->value, 'active' => $active]);
        $u->forceFill(['auth_source' => 'ldap', 'directory_guid' => 'guid-'.$username])->save();

        return $u;
    }

    private function admin(): User
    {
        return User::create(['name' => 'Admin local', 'username' => 'admin1', 'password' => bcrypt('x'),
            'role' => UserRole::ADMIN->value, 'active' => true]);
    }

    public function test_sync_actualiza_rol_y_desactiva_a_quien_salio_del_directorio_o_de_sus_grupos(): void
    {
        $this->directoryUser('ana', UserRole::TECNICO);
        $this->directoryUser('beto');
        $this->directoryUser('carla');
        $this->directoryUser('dario');
        $this->directoryUser('eva');
        $local = User::create(['name' => 'Local', 'username' => 'local1', 'password' => bcrypt('x'), 'role' => UserRole::ADMIN->value, 'active' => true]);

        $this->dir->add('ana', 'x', ['cn=rad-radiologos,ou=grupos,dc=ejemplo,dc=test']); // sube a médico
        $this->dir->add('beto', 'x', ['cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test']);   // sin cambio
        $this->dir->add('carla', 'x', ['cn=otros,ou=grupos,dc=ejemplo,dc=test']);         // sin grupo mapeado
        $this->dir->add('eva', 'x', ['cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test']);
        // dario ya no está en el directorio.

        $this->artisan('ldap:sync')->assertSuccessful();

        $this->assertSame(UserRole::MEDICO, User::where('username', 'ana')->first()->role);
        $this->assertTrue(User::where('username', 'beto')->first()->active);
        $this->assertFalse(User::where('username', 'carla')->first()->active);
        $this->assertFalse(User::where('username', 'dario')->first()->active);
        $this->assertTrue(User::where('username', 'eva')->first()->active);
        // La cuenta local no se toca ni se consulta.
        $this->assertTrue($local->fresh()->active);
        $this->assertNotContains('find:local1', $this->dir->calls);
    }

    public function test_sync_no_cambia_nada_si_el_directorio_falla_o_si_desactivaria_demasiadas(): void
    {
        foreach (['u1', 'u2', 'u3', 'u4', 'u5'] as $u) {
            $this->directoryUser($u);
        }

        $this->dir->down = true;
        $this->artisan('ldap:sync')->assertFailed();
        $this->assertSame(5, User::where('auth_source', 'ldap')->where('active', true)->count());

        // Directorio arriba pero vacío (filtro o base mal escritos): el tope lo detiene.
        $this->dir->down = false;
        $this->artisan('ldap:sync')->assertFailed();
        $this->assertSame(5, User::where('auth_source', 'ldap')->where('active', true)->count());

        $this->artisan('ldap:sync', ['--force' => true])->assertSuccessful();
        $this->assertSame(0, User::where('auth_source', 'ldap')->where('active', true)->count());
    }

    public function test_sync_import_da_de_alta_solo_a_quien_esta_en_grupos_mapeados_y_dry_run_no_escribe(): void
    {
        $this->dir->add('nuevo.tec', 'x', ['cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test']);
        $this->dir->add('sin.grupo', 'x', ['cn=otros,ou=grupos,dc=ejemplo,dc=test']);
        $this->dir->add('baja', 'x', ['cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test'], ['disabled' => true]);

        $this->artisan('ldap:sync', ['--import' => true, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, User::count());

        $this->artisan('ldap:sync', ['--import' => true])->assertSuccessful();
        $this->assertSame(['nuevo.tec'], User::pluck('username')->all());
        $this->assertSame(UserRole::TECNICO, User::first()->role);
        $this->assertSame('ldap', User::first()->auth_source);
    }

    public function test_pantalla_solo_para_admin_y_sin_la_contrasena_de_servicio(): void
    {
        $tecnico = User::create(['name' => 'Tec', 'username' => 'tec1', 'password' => bcrypt('x'), 'role' => UserRole::TECNICO->value, 'active' => true]);
        $this->actingAs($tecnico)->get('/configuracion/directorio')->assertForbidden();

        $response = $this->actingAs($this->admin())->get('/configuracion/directorio');
        $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('DirectorioLdap')
            ->where('status.enabled', true)
            ->where('status.bind_password_set', true)
            ->has('mappings', 2));
        $this->assertStringNotContainsString('secreto-de-servicio-prueba', $response->getContent());
    }

    public function test_admin_crea_edita_y_borra_mapeos_con_bitacora_y_no_puede_mapear_roles_con_ficha(): void
    {
        $this->actingAs($this->admin());

        $this->post('/configuracion/directorio/mapeos', ['group' => 'cn=rad-recepcion,ou=grupos,dc=ejemplo,dc=test', 'role' => UserRole::RECEPCION->value, 'branch_id' => null, 'priority' => 50])
            ->assertSessionHasNoErrors();
        $m = LdapGroupMapping::where('group', 'cn=rad-recepcion,ou=grupos,dc=ejemplo,dc=test')->firstOrFail();
        $this->assertSame(UserRole::RECEPCION, $m->role);

        $this->post('/configuracion/directorio/mapeos', ['id' => $m->id, 'group' => $m->group, 'role' => UserRole::CAPTURISTA->value, 'priority' => 50])
            ->assertSessionHasNoErrors();
        $this->assertSame(UserRole::CAPTURISTA, $m->fresh()->role);

        $this->post('/configuracion/directorio/mapeos', ['group' => 'cn=referentes,ou=grupos,dc=ejemplo,dc=test', 'role' => UserRole::DOCTOR->value, 'priority' => 1])
            ->assertSessionHasErrors('role');
        $this->post('/configuracion/directorio/mapeos', ['group' => 'cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test', 'role' => UserRole::MEDICO->value, 'priority' => 1])
            ->assertSessionHasErrors('group');

        $this->delete("/configuracion/directorio/mapeos/{$m->id}")->assertRedirect();
        $this->assertNull($m->fresh());

        $this->assertDatabaseHas('audit_log', ['action' => 'USER_DIRECTORY_MAPPING_SAVED']);
        $this->assertDatabaseHas('audit_log', ['action' => 'USER_DIRECTORY_MAPPING_DELETED']);
    }

    public function test_prueba_de_conexion_muestra_grupos_y_rol_sin_pedir_contrasena(): void
    {
        $this->dir->add('ana', 'x', ['cn=rad-radiologos,ou=grupos,dc=ejemplo,dc=test']);

        $this->actingAs($this->admin())->post('/configuracion/directorio/probar', ['username' => 'ana'])
            ->assertSessionHas('ldap_test', fn ($r) => $r['ok'] === true && $r['user']['role'] === UserRole::MEDICO->label());
        $this->assertSame(['ping', 'find:ana'], $this->dir->calls);
    }

    public function test_resolutor_compara_dn_sin_mayusculas_ni_espacios_y_nunca_por_nombre_solo(): void
    {
        $maps = collect([
            new LdapGroupMapping(['group' => 'CN=Rad Tecnicos, OU=Grupos ,DC=Ejemplo,DC=Test', 'role' => UserRole::TECNICO->value, 'priority' => 100]),
            new LdapGroupMapping(['group' => 'cn=Rayos\, Sala 2,ou=grupos,dc=ejemplo,dc=test', 'role' => UserRole::RECEPCION->value, 'priority' => 100]),
        ]);
        $maps[0]->id = 1;
        $maps[1]->id = 2;

        $this->assertSame(UserRole::TECNICO, GroupRoleResolver::resolve(['cn=rad tecnicos,ou=grupos,dc=ejemplo,dc=test'], $maps)?->role);
        $this->assertSame(UserRole::RECEPCION, GroupRoleResolver::resolve(['CN=Rayos\, Sala 2, OU=Grupos,DC=Ejemplo,DC=Test'], $maps)?->role);
        $this->assertNull(GroupRoleResolver::resolve(['cn=rad tecnicos,ou=otros,dc=ejemplo,dc=test'], $maps));
        $this->assertNull(GroupRoleResolver::resolve([], $maps));
    }
}
