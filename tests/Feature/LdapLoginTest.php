<?php

namespace Tests\Feature;

use App\Domain\Ldap\DirectoryClient;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\LdapGroupMapping;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Fakes\FakeDirectoryClient;
use Tests\TestCase;

/**
 * Acceso con directorio LDAP o AD (numerales 4 y 74; docs/LDAP.md) con un directorio en memoria.
 * La prueba contra un slapd real está en LdapLabServerTest.
 */
class LdapLoginTest extends TestCase
{
    use RefreshDatabase;

    private FakeDirectoryClient $dir;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ldap.enabled' => true]);
        $this->dir = new FakeDirectoryClient;
        $this->app->instance(DirectoryClient::class, $this->dir);
        $this->branch = Branch::create(['name' => 'Sucursal Centro']);

        LdapGroupMapping::create(['group' => 'cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test', 'role' => UserRole::TECNICO->value, 'branch_id' => $this->branch->id, 'priority' => 100]);
        LdapGroupMapping::create(['group' => 'cn=rad-radiologos,ou=grupos,dc=ejemplo,dc=test', 'role' => UserRole::MEDICO->value, 'priority' => 100]);
        LdapGroupMapping::create(['group' => 'cn=rad-admins,ou=grupos,dc=ejemplo,dc=test', 'role' => UserRole::ADMIN->value, 'priority' => 100]);
    }

    private function login(string $login, string $password)
    {
        return $this->post('/login', ['login' => $login, 'password' => $password]);
    }

    private function localUser(string $username, UserRole $role = UserRole::RECEPCION, string $password = 'clave-local-1'): User
    {
        return User::create(['name' => 'Local '.$username, 'username' => $username, 'email' => null,
            'password' => bcrypt($password), 'role' => $role->value, 'active' => true]);
    }

    public function test_usuario_valido_del_directorio_entra_y_se_da_de_alta_con_su_rol_y_unidad(): void
    {
        $this->dir->add('beto.tecnico', 'Clave-Dir-1', ['cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test']);

        $this->login('beto.tecnico', 'Clave-Dir-1')->assertRedirect('/dashboard');

        $user = User::where('username', 'beto.tecnico')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('ldap', $user->auth_source);
        $this->assertSame(UserRole::TECNICO, $user->role);
        $this->assertSame($this->branch->id, $user->branch_id);
        $this->assertSame('guid-beto.tecnico', $user->directory_guid);
        // La contraseña del directorio no se guarda: la local es aleatoria.
        $this->assertFalse(Hash::check('Clave-Dir-1', $user->password));
        $this->assertDatabaseHas('audit_log', ['action' => 'USER_DIRECTORY_PROVISIONED', 'user_id' => $user->id]);
        $this->assertDatabaseHas('audit_log', ['action' => 'LOGIN_SUCCESS', 'user_id' => $user->id]);
        $this->assertStringNotContainsString('Clave-Dir-1', AuditLog::pluck('description')->implode(' '));
    }

    public function test_contrasena_equivocada_o_vacia_no_entra_ni_crea_cuenta(): void
    {
        $this->dir->add('beto.tecnico', 'Clave-Dir-1', ['cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test']);

        $this->login('beto.tecnico', 'otra')->assertSessionHasErrors('login');
        $this->login('beto.tecnico', '')->assertSessionHasErrors('password');

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['username' => 'beto.tecnico']);
        $this->assertDatabaseHas('audit_log', ['action' => 'LOGIN_FAILED']);
    }

    public function test_cuenta_deshabilitada_en_el_directorio_no_entra_y_la_local_queda_inactiva(): void
    {
        $this->dir->add('carla', 'Clave-Dir-3', ['cn=rad-radiologos,ou=grupos,dc=ejemplo,dc=test']);
        $this->login('carla', 'Clave-Dir-3')->assertRedirect('/dashboard');
        $this->post('/logout');

        // El directorio la deshabilita (en AD, userAccountControl con el bit 2).
        $this->dir->add('carla', 'Clave-Dir-3', ['cn=rad-radiologos,ou=grupos,dc=ejemplo,dc=test'], ['disabled' => true]);
        $this->login('carla', 'Clave-Dir-3')->assertSessionHasErrors('login');

        $this->assertGuest();
        $carla = User::where('username', 'carla')->first();
        $this->assertFalse($carla->active);
        $this->assertNotNull($carla->directory_disabled_at);
        $this->assertDatabaseHas('audit_log', ['action' => 'USER_DIRECTORY_DISABLED', 'user_id' => $carla->id]);
        $this->assertDatabaseHas('audit_log', ['action' => 'LOGIN_BLOCKED_INACTIVE']);
    }

    public function test_al_reactivarse_en_el_directorio_vuelve_a_entrar_pero_una_baja_manual_se_respeta(): void
    {
        $this->dir->add('carla', 'Clave-Dir-3', ['cn=rad-radiologos,ou=grupos,dc=ejemplo,dc=test']);
        $this->login('carla', 'Clave-Dir-3');
        $this->post('/logout');
        $this->dir->remove('carla');
        // La baja por ausencia la hace ldap:sync; un intento de acceso ya no da de baja (revisión 2.0, I1).
        $this->artisan('ldap:sync')->assertSuccessful();
        $this->assertFalse(User::where('username', 'carla')->first()->active);

        // Vuelve al directorio: la baja era del directorio, se reactiva.
        $this->dir->add('carla', 'Clave-Dir-3', ['cn=rad-radiologos,ou=grupos,dc=ejemplo,dc=test']);
        $this->login('carla', 'Clave-Dir-3')->assertRedirect('/dashboard');
        $this->post('/logout');

        // El Administrador la desactiva a mano: el directorio no la reabre.
        User::where('username', 'carla')->update(['active' => false]);
        $this->login('carla', 'Clave-Dir-3')->assertSessionHasErrors('login');
        $this->assertGuest();
        $this->assertFalse(User::where('username', 'carla')->first()->active);
    }

    public function test_sin_grupo_mapeado_no_entra_ni_se_crea_la_cuenta(): void
    {
        $this->dir->add('dario', 'Clave-Dir-4', ['cn=otros,ou=grupos,dc=ejemplo,dc=test']);

        $this->login('dario', 'Clave-Dir-4')->assertSessionHasErrors('login');

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['username' => 'dario']);
        $this->assertDatabaseHas('audit_log', ['action' => 'LOGIN_LDAP_NO_GROUP']);
    }

    public function test_con_varios_grupos_gana_la_prioridad_y_en_empate_el_rol_con_menos_permisos(): void
    {
        $groups = ['cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test', 'cn=rad-admins,ou=grupos,dc=ejemplo,dc=test'];
        $this->dir->add('eva', 'Clave-Dir-5', $groups);

        $this->login('eva', 'Clave-Dir-5')->assertRedirect('/dashboard');
        $this->assertSame(UserRole::TECNICO, User::where('username', 'eva')->first()->role);
        $this->post('/logout');

        // El Administrador decide que ese grupo manda: le baja la prioridad.
        LdapGroupMapping::where('role', UserRole::ADMIN->value)->update(['priority' => 10]);
        $this->login('eva', 'Clave-Dir-5')->assertRedirect('/dashboard');
        $this->assertSame(UserRole::ADMIN, User::where('username', 'eva')->first()->role);
    }

    public function test_el_rol_se_actualiza_desde_el_directorio_en_cada_acceso(): void
    {
        $this->dir->add('ana', 'Clave-Dir-2', ['cn=rad-radiologos,ou=grupos,dc=ejemplo,dc=test']);
        $this->login('ana', 'Clave-Dir-2');
        $this->assertSame(UserRole::MEDICO, User::where('username', 'ana')->first()->role);
        $this->post('/logout');

        $this->dir->add('ana', 'Clave-Dir-2', ['cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test']);
        $this->login('ana', 'Clave-Dir-2')->assertRedirect('/dashboard');

        $ana = User::where('username', 'ana')->first();
        $this->assertSame(UserRole::TECNICO, $ana->role);
        $this->assertSame($this->branch->id, $ana->branch_id);
        $this->assertDatabaseHas('audit_log', ['action' => 'USER_DIRECTORY_UPDATED', 'user_id' => $ana->id]);
    }

    public function test_nadie_recibe_mas_permisos_de_los_que_da_su_grupo(): void
    {
        $this->dir->add('beto.tecnico', 'Clave-Dir-1', ['cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test']);
        $this->login('beto.tecnico', 'Clave-Dir-1');

        $this->get('/configuracion/directorio')->assertForbidden();
        $this->post('/configuracion/directorio/mapeos', ['group' => 'x', 'role' => UserRole::ADMIN->value, 'priority' => 1])->assertForbidden();
        $this->get('/bitacora')->assertForbidden();
        $this->assertSame(0, LdapGroupMapping::where('group', 'x')->count());
    }

    public function test_cuenta_local_entra_con_su_contrasena_y_nunca_consulta_el_directorio(): void
    {
        $this->localUser('admin.emergencia', UserRole::ADMIN, 'Emergencia-Local-1');
        // Aun si el directorio tiene a alguien con el mismo usuario y otra contraseña.
        $this->dir->add('admin.emergencia', 'Clave-Del-Directorio', ['cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test']);

        $this->login('admin.emergencia', 'Clave-Del-Directorio')->assertSessionHasErrors('login');
        $this->assertGuest();

        $this->dir->down = true; // directorio caído: la cuenta local sigue entrando
        $this->login('admin.emergencia', 'Emergencia-Local-1')->assertRedirect('/dashboard');

        $this->assertSame([], $this->dir->calls);
        $this->assertSame('local', User::where('username', 'admin.emergencia')->first()->auth_source);
        $this->assertSame(UserRole::ADMIN, User::where('username', 'admin.emergencia')->first()->role);
    }

    public function test_el_directorio_no_toma_una_cuenta_local_con_el_mismo_usuario(): void
    {
        $this->localUser('recep1');
        // Entra por correo (otro identificador) y el directorio responde con el usuario de la cuenta local.
        $this->dir->add('recep1', 'Clave-Dir-6', ['cn=rad-radiologos,ou=grupos,dc=ejemplo,dc=test'], ['email' => 'recep1@ejemplo.test']);
        $this->dir->people['recep1@ejemplo.test'] = $this->dir->people['recep1'];

        $this->login('recep1@ejemplo.test', 'Clave-Dir-6')->assertSessionHasErrors('login');

        $this->assertGuest();
        $local = User::where('username', 'recep1')->first();
        $this->assertSame('local', $local->auth_source);
        $this->assertSame(UserRole::RECEPCION, $local->role);
        $this->assertDatabaseHas('audit_log', ['action' => 'LOGIN_LDAP_CONFLICT']);
    }

    public function test_otra_persona_del_directorio_con_el_mismo_usuario_no_hereda_la_cuenta(): void
    {
        $this->dir->add('fer', 'Clave-Dir-7', ['cn=rad-radiologos,ou=grupos,dc=ejemplo,dc=test'], ['guid' => 'guid-original']);
        $this->login('fer', 'Clave-Dir-7');
        $this->post('/logout');

        // La cuenta se borró en el directorio y se creó otra con el mismo usuario (otro GUID).
        $this->dir->add('fer', 'Clave-Dir-8', ['cn=rad-admins,ou=grupos,dc=ejemplo,dc=test'], ['guid' => 'guid-nuevo']);
        $this->login('fer', 'Clave-Dir-8')->assertSessionHasErrors('login');

        $this->assertGuest();
        $this->assertSame(UserRole::MEDICO, User::where('username', 'fer')->first()->role);
        $this->assertDatabaseHas('audit_log', ['action' => 'LOGIN_LDAP_CONFLICT']);
    }

    public function test_directorio_caido_falla_cerrado(): void
    {
        $this->dir->add('beto.tecnico', 'Clave-Dir-1', ['cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test']);
        $this->dir->down = true;

        $this->login('beto.tecnico', 'Clave-Dir-1')->assertSessionHasErrors('login');

        $this->assertGuest();
        $this->assertDatabaseHas('audit_log', ['action' => 'LOGIN_LDAP_UNAVAILABLE']);
    }

    public function test_apagado_no_consulta_el_directorio_y_la_cuenta_ldap_no_entra_con_contrasena_local(): void
    {
        config(['ldap.enabled' => false]);
        $this->dir->add('beto.tecnico', 'Clave-Dir-1', ['cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test']);
        $this->login('beto.tecnico', 'Clave-Dir-1')->assertSessionHasErrors('login');
        $this->assertDatabaseMissing('users', ['username' => 'beto.tecnico']);

        // Una cuenta del directorio con una contraseña local conocida (p. ej. puesta a mano) no entra.
        $ldapUser = $this->localUser('ldap.user', UserRole::TECNICO, 'Local-Conocida-1');
        $ldapUser->forceFill(['auth_source' => 'ldap'])->save();
        $this->login('ldap.user', 'Local-Conocida-1')->assertSessionHasErrors('login');

        $this->assertGuest();
        $this->assertSame([], $this->dir->calls);
        $this->assertDatabaseHas('audit_log', ['action' => 'LOGIN_BLOCKED_DIRECTORY']);
    }

    public function test_el_limite_de_intentos_sigue_igual_para_el_directorio(): void
    {
        $this->dir->add('beto.tecnico', 'Clave-Dir-1', ['cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test']);
        foreach (range(1, 5) as $ignored) {
            $this->login('beto.tecnico', 'mala')->assertSessionHasErrors('login');
        }

        $this->login('beto.tecnico', 'Clave-Dir-1')->assertStatus(429);
        $this->assertGuest();
    }

    public function test_sesion_abierta_de_cuenta_dada_de_baja_se_cierra(): void
    {
        $this->dir->add('beto.tecnico', 'Clave-Dir-1', ['cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test']);
        $this->login('beto.tecnico', 'Clave-Dir-1');
        $this->assertAuthenticated();

        $this->dir->remove('beto.tecnico');
        $this->artisan('ldap:sync')->assertSuccessful();

        // En producción cada petición relee la cuenta de la base; aquí se refresca a mano.
        $this->actingAs(User::where('username', 'beto.tecnico')->first());
        $this->get('/dashboard')->assertRedirect('/');
        $this->assertGuest();
        $this->assertDatabaseHas('audit_log', ['action' => 'USER_DIRECTORY_SESSION_CLOSED']);
    }

    public function test_cuenta_del_directorio_no_cambia_su_contrasena_aqui(): void
    {
        $this->dir->add('beto.tecnico', 'Clave-Dir-1', ['cn=rad-tecnicos,ou=grupos,dc=ejemplo,dc=test']);
        $this->login('beto.tecnico', 'Clave-Dir-1');
        $before = User::where('username', 'beto.tecnico')->first()->password;

        $this->put('/configuracion/contrasena', ['current_password' => 'Clave-Dir-1', 'password' => 'Nueva-Clave-9', 'password_confirmation' => 'Nueva-Clave-9'])
            ->assertSessionHasErrors('password');

        $this->assertSame($before, User::where('username', 'beto.tecnico')->first()->password);
    }
}
