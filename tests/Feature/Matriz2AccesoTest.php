<?php

namespace Tests\Feature;

use App\Domain\Access\AccessPolicy;
use App\Enums\BranchModule;
use App\Enums\UserRole;
use App\Http\Middleware\EnforceSingleSession;
use App\Http\Middleware\RequirePasswordChange;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Matriz 2, renglones 4, 5, 7 y 8: portal del paciente apagado por la instalación, sesión única por usuario,
 * credenciales ASCII y vencimiento de la contraseña configurable por el Administrador.
 */
class Matriz2AccesoTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::flushCache();
    }

    private function user(UserRole $role = UserRole::RECEPCION, array $extra = []): User
    {
        $u = User::create([
            'name' => 'Persona de prueba', 'username' => 'persona'.uniqid(), 'password' => 'Clave.2026',
            'role' => $role->value, 'branch_id' => $this->main->id,
        ]);
        $u->forceFill($extra)->save();

        return $u->fresh();
    }

    // ── Renglón 5: sesión única ─────────────────────────────────────────────

    public function test_un_inicio_de_sesion_nuevo_cierra_la_sesion_anterior(): void
    {
        $u = $this->user();
        $this->post('/login', ['login' => $u->username, 'password' => 'Clave.2026'])->assertRedirect();
        $this->assertAuthenticatedAs($u);
        $first = session(AccessPolicy::SESSION_KEY);
        $this->assertNotNull($first);
        $this->assertSame($first, $u->fresh()->session_token);
        $this->get('/configuracion')->assertOk();

        // La misma cuenta entra en otro equipo: cambia la marca vigente.
        AccessPolicy::rotate($u->fresh());
        $this->assertNotSame($first, $u->fresh()->session_token);

        // La sesión anterior se cierra en su siguiente petición, con aviso y bitácora.
        $this->app['auth']->forgetGuards(); // cada petición real relee la cuenta
        $this->get('/configuracion')->assertRedirect('/')->assertSessionHas('status', EnforceSingleSession::MESSAGE);
        $this->assertGuest();
        $this->assertTrue(AuditLog::where('user_id', $u->id)->where('action', 'SESSION_REPLACED')->exists());
        $this->getJson('/configuracion')->assertStatus(401);
    }

    public function test_la_sesion_nueva_sigue_y_la_marca_no_sale_al_navegador(): void
    {
        $u = $this->user();
        AccessPolicy::rotate($u);
        $u = $u->fresh();
        $this->actingAs($u)->withSession([AccessPolicy::SESSION_KEY => $u->session_token])->get('/configuracion')->assertOk();
        $this->assertArrayNotHasKey('session_token', $u->toArray());
    }

    public function test_sesion_unica_apagada_o_cuenta_demo_no_cierran_sesiones(): void
    {
        $u = $this->user();
        AccessPolicy::rotate($u);
        // Sesión sin la marca vigente (otro equipo): con el ajuste apagado sigue.
        Setting::set(AccessPolicy::SINGLE_SESSION, false);
        $this->actingAs($u->fresh())->withSession([AccessPolicy::SESSION_KEY => 'otra'])->get('/configuracion')->assertOk();

        Setting::set(AccessPolicy::SINGLE_SESSION, true);
        $demo = $this->user(UserRole::RECEPCION, ['is_demo' => true, 'session_token' => 'vigente']);
        $this->actingAs($demo)->withSession([AccessPolicy::SESSION_KEY => 'otra'])->get('/configuracion')->assertOk();
    }

    public function test_solo_el_administrador_configura_la_seguridad_de_acceso(): void
    {
        $payload = ['single_session' => false, 'password_max_age_days' => 90];
        $this->actingAs($this->user(UserRole::ADMINISTRATIVO))->put('/configuracion/seguridad-acceso', $payload)->assertForbidden();
        $this->actingAs($this->user(UserRole::MEDICO))->put('/configuracion/seguridad-acceso', $payload)->assertForbidden();
        $this->assertTrue(AccessPolicy::singleSessionEnabled());

        $admin = $this->user(UserRole::ADMIN);
        $this->actingAs($admin)->put('/configuracion/seguridad-acceso', $payload)->assertRedirect();
        $this->assertFalse(AccessPolicy::singleSessionEnabled());
        $this->assertSame(90, AccessPolicy::passwordMaxAgeDays());
        $this->assertTrue(AuditLog::where('user_id', $admin->id)->where('action', 'ACCESS_POLICY_UPDATED')->exists());
        $this->actingAs($admin)->put('/configuracion/seguridad-acceso', ['single_session' => true, 'password_max_age_days' => -1])
            ->assertSessionHasErrors('password_max_age_days');
    }

    // ── Renglón 7: credenciales ASCII ───────────────────────────────────────

    public function test_usuario_y_contrasena_solo_aceptan_ascii(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $base = ['name' => 'Nueva persona', 'role' => UserRole::RECEPCION->value, 'show_kpis' => false, 'active' => true];

        foreach (['ñandú', 'usuario東京', 'مستخدم'] as $bad) {
            $this->actingAs($admin)->post('/configuracion/usuarios', $base + ['username' => $bad, 'password' => 'Clave.2026'])
                ->assertSessionHasErrors('username');
        }
        foreach (['contraseña1', 'パスワード123', 'clave con espacio'] as $bad) {
            $this->actingAs($admin)->post('/catalogs/users', $base + ['username' => 'nuevo.uno', 'password' => $bad])
                ->assertSessionHasErrors('password');
        }
        $this->actingAs($admin)->post('/configuracion/usuarios', $base + ['username' => 'nuevo.dos_3', 'password' => 'Clave#2026!'])
            ->assertSessionHasNoErrors();
        $this->assertTrue(User::where('username', 'nuevo.dos_3')->exists());

        // El cambio por el propio usuario también exige ASCII.
        $u = $this->user();
        $this->actingAs($u)->put('/configuracion/contrasena', [
            'current_password' => 'Clave.2026', 'password' => 'Contraseña2026', 'password_confirmation' => 'Contraseña2026',
        ])->assertSessionHasErrors('password');
    }

    // ── Renglón 8: cambio por el usuario y vencimiento ──────────────────────

    public function test_contrasena_vencida_obliga_a_cambiarla_y_luego_deja_seguir(): void
    {
        Setting::set(AccessPolicy::PASSWORD_MAX_AGE, 30);
        $u = $this->user();
        $u->forceFill(['password_changed_at' => now()->subDays(31)])->saveQuietly();
        $u = $u->fresh();
        $this->assertTrue(AccessPolicy::passwordExpired($u));

        $this->actingAs($u)->get('/dashboard')->assertRedirect('/configuracion?tab=cuenta')
            ->assertSessionHas('error', RequirePasswordChange::MESSAGE);
        $this->actingAs($u)->getJson('/agenda/diferidas')->assertForbidden();
        $this->actingAs($u)->get('/configuracion')->assertOk();

        $this->actingAs($u)->put('/configuracion/contrasena', [
            'current_password' => 'Clave.2026', 'password' => 'Nueva.2027', 'password_confirmation' => 'Nueva.2027',
        ])->assertSessionHasNoErrors();
        $u = $u->fresh();
        $this->assertFalse(AccessPolicy::passwordExpired($u));
        $this->assertSame(30, AccessPolicy::passwordDaysLeft($u));
        $this->actingAs($u)->get('/dashboard')->assertOk();
    }

    public function test_el_vencimiento_no_aplica_a_cuentas_del_directorio_ni_sin_configurar(): void
    {
        $u = $this->user();
        $u->forceFill(['password_changed_at' => now()->subYears(3)])->saveQuietly();
        $this->assertFalse(AccessPolicy::passwordExpired($u->fresh()), 'sin vencimiento configurado');

        Setting::set(AccessPolicy::PASSWORD_MAX_AGE, 30);
        $ldap = $this->user();
        $ldap->forceFill(['auth_source' => 'ldap', 'password_changed_at' => now()->subYears(3)])->saveQuietly();
        $this->assertFalse(AccessPolicy::passwordExpired($ldap->fresh()));
        $this->actingAs($ldap->fresh())->get('/dashboard')->assertOk();
    }

    // ── Renglón 4: los pacientes no entran ──────────────────────────────────

    public function test_portal_del_paciente_apagado_por_la_instalacion(): void
    {
        $study = $this->studyIn($this->main);
        $this->get('/resultados')->assertOk();
        $this->assertTrue($study->portalEnabled());

        config(['portal.patients_enabled' => false]);
        foreach (['/resultados', '/resultados/verificar', '/resultados/ver/abc', '/portal/login', '/portal', '/portal/crear-cuenta'] as $path) {
            $this->get($path)->assertNotFound();
        }
        $this->post('/portal/login/code', ['email' => 'x@example.test'])->assertNotFound();
        $this->assertFalse(BranchModule::PORTAL->availableInInstance());
        $this->assertFalse($study->fresh()->portalEnabled());
        // El personal sigue entrando.
        $this->get('/login')->assertOk();
        $this->actingAs($this->user())->get('/dashboard')->assertOk();
    }
}
