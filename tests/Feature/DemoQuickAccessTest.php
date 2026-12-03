<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use App\Support\DemoAccess;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\DemoUsersSeeder;
use Database\Seeders\FeatureFlagsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * ACCESOS RÁPIDOS DEL DEMO, DESDE EL SERVIDOR (patrón común de los sistemas de la familia Exclie).
 *
 * Antes el login traía las cuentas con `password: 'password'` escritas en el JS público. Ahora:
 *  - el login recibe perfiles (key, puesto, descripción) — nunca correos ni contraseñas;
 *  - POST /demo-login resuelve la cuenta demo en el servidor, regenera sesión y audita;
 *  - con la base en vivo (`clinic_live`) no hay accesos, /demo-login da 404, las cuentas demo no
 *    entran ni con contraseña (su sesión abierta se cierra) y los seeders demo no siembran nada.
 */
class DemoQuickAccessTest extends TestCase
{
    use RefreshDatabase;

    private function seedDemo(): void
    {
        $this->seed(DemoCatalogSeeder::class);
        $this->seed(DemoUsersSeeder::class);
    }

    private function goLive(): void
    {
        Setting::set(DemoAccess::CLINIC_LIVE, true);
    }

    // ── Login: perfiles sin credenciales ────────────────────────────────────────

    public function test_el_login_ofrece_perfiles_sin_correos_ni_contrasenas(): void
    {
        $this->seedDemo();

        $response = $this->get('/');

        $response->assertInertia(fn (Assert $page) => $page
            ->component('Auth/Login')
            ->has('demoProfiles', count(DemoAccess::PROFILES))
            ->has('demoProfiles.0', fn (Assert $p) => $p->hasAll(['key', 'label', 'description'])));

        $profiles = json_encode($response->viewData('page')['props']['demoProfiles']);
        $this->assertStringNotContainsString('@', $profiles, 'Los perfiles no deben exponer correos.');
        $this->assertStringNotContainsStringIgnoringCase('password', $profiles);

        // Ninguna prop de la página de login contiene la palabra password (ni valores ni llaves).
        $props = json_encode($response->viewData('page')['props']);
        $this->assertStringNotContainsStringIgnoringCase('password', $props);
        $this->assertStringNotContainsString('@exclierad.test', $props);
    }

    public function test_el_codigo_del_login_no_trae_credenciales_escritas(): void
    {
        // Fuente: ningún componente Vue/JS lleva una contraseña literal ni cuentas demo.
        $credential = '/\bpassword\s*:\s*[\'"][^\'"]+[\'"]/i';
        $sources = array_merge(
            File::allFiles(resource_path('js')),
            is_dir(public_path('build')) ? File::allFiles(public_path('build')) : [],
        );

        $hallazgos = [];
        foreach ($sources as $file) {
            if (! in_array($file->getExtension(), ['vue', 'js'], true)) {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (preg_match($credential, $code) || preg_match('/@exclierad\.test/i', $code)) {
                $hallazgos[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $hallazgos, 'Credenciales o cuentas demo escritas en el JS público: '.implode(', ', $hallazgos));
    }

    // ── POST /demo-login ─────────────────────────────────────────────────────────

    public function test_demo_login_inicia_sesion_con_la_cuenta_del_perfil_y_audita(): void
    {
        $this->seedDemo();

        $this->post('/demo-login', ['profile' => 'medico'])->assertRedirect('/dashboard');

        $medico = User::where('email', DemoAccess::PROFILES['medico']['email'])->firstOrFail();
        $this->assertAuthenticatedAs($medico);
        $this->assertSame(UserRole::MEDICO, $medico->role);
        $this->assertTrue(AuditLog::where('action', 'DEMO_LOGIN')->where('user_id', $medico->id)->exists());
    }

    public function test_demo_login_rechaza_un_perfil_desconocido(): void
    {
        $this->seedDemo();

        $this->post('/demo-login', ['profile' => 'root'])->assertSessionHasErrors('profile');
        $this->assertGuest();
    }

    public function test_demo_login_no_entra_a_una_cuenta_que_no_es_demo(): void
    {
        // Una cuenta real con el mismo correo de un perfil NO es una cuenta demo: 404.
        $branch = Branch::create(['name' => 'Matriz']);
        User::create([
            'name' => 'Admin real', 'email' => DemoAccess::PROFILES['direccion']['email'],
            'password' => 'otra-clave-segura', 'role' => UserRole::ADMIN, 'branch_id' => $branch->id,
        ]);

        $this->post('/demo-login', ['profile' => 'direccion'])->assertNotFound();
        $this->assertGuest();
    }

    public function test_con_clinic_live_no_hay_accesos_rapidos_y_demo_login_da_404(): void
    {
        $this->seedDemo();
        $this->goLive();

        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('demoProfiles', []));
        $this->post('/demo-login', ['profile' => 'direccion'])->assertNotFound();
        $this->assertGuest();
    }

    public function test_con_los_accesos_apagados_demo_login_da_404(): void
    {
        $this->seedDemo();
        Setting::set(DemoAccess::QUICK_ACCESS, false);

        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('demoProfiles', []));
        $this->post('/demo-login', ['profile' => 'direccion'])->assertNotFound();
    }

    // ── Login con contraseña ─────────────────────────────────────────────────────

    public function test_en_modo_demo_una_cuenta_demo_entra_con_contrasena(): void
    {
        $this->seedDemo();

        $this->post('/login', ['email' => 'recepcion@exclierad.test', 'password' => 'password'])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticated();
    }

    public function test_con_clinic_live_una_cuenta_demo_no_entra_ni_con_contrasena(): void
    {
        $this->seedDemo();
        $this->goLive();

        $this->post('/login', ['email' => 'admin@exclierad.test', 'password' => 'password'])
            ->assertSessionHasErrors('login');
        $this->assertGuest();
        $this->assertTrue(AuditLog::where('action', 'LOGIN_BLOCKED_DEMO')->exists());

        // La cuenta no se borra: solo se bloquea.
        $this->assertTrue(User::where('email', 'admin@exclierad.test')->where('is_demo', true)->exists());
    }

    public function test_con_clinic_live_una_cuenta_real_si_entra(): void
    {
        $this->seedDemo();
        $this->goLive();
        User::create([
            'name' => 'Directora', 'email' => 'direccion@clinica.mx', 'password' => 'clave-real-123',
            'role' => UserRole::ADMIN, 'branch_id' => Branch::first()->id,
        ]);

        $this->post('/login', ['email' => 'direccion@clinica.mx', 'password' => 'clave-real-123'])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticated();
    }

    public function test_al_declarar_la_base_en_vivo_se_cierra_la_sesion_demo_abierta(): void
    {
        $this->seedDemo();
        $demo = User::where('email', 'recepcion@exclierad.test')->firstOrFail();
        $this->actingAs($demo);
        $this->goLive();

        $this->get('/dashboard')->assertRedirect('/');
        $this->assertGuest();
        $this->assertTrue(AuditLog::where('action', 'DEMO_SESSION_CLOSED')->where('user_id', $demo->id)->exists());
    }

    // ── Configuración (solo admin, con confirmación) ─────────────────────────────

    public function test_declarar_en_vivo_exige_confirmacion_y_un_administrador_real(): void
    {
        $this->seedDemo();
        $admin = User::where('email', 'admin@exclierad.test')->firstOrFail();

        // Sin CONFIRMO: no cambia.
        $this->actingAs($admin)->put('/configuracion/demo', ['clinic_live' => true, 'quick_access_enabled' => true])
            ->assertSessionHasErrors('confirmation');
        $this->assertFalse(DemoAccess::clinicLive());

        // Con CONFIRMO pero sin administrador propio: no cambia (nadie podría entrar después).
        $this->actingAs($admin)->put('/configuracion/demo', ['clinic_live' => true, 'quick_access_enabled' => true, 'confirmation' => 'CONFIRMO'])
            ->assertSessionHasErrors('clinic_live');
        $this->assertFalse(DemoAccess::clinicLive());

        User::create([
            'name' => 'Directora', 'email' => 'direccion@clinica.mx', 'password' => 'clave-real-123',
            'role' => UserRole::ADMIN, 'branch_id' => Branch::first()->id,
        ]);
        $this->actingAs($admin)->put('/configuracion/demo', ['clinic_live' => true, 'quick_access_enabled' => true, 'confirmation' => 'confirmo'])
            ->assertSessionHasNoErrors();
        $this->assertTrue(DemoAccess::clinicLive());
        $this->assertTrue(AuditLog::where('action', 'SETTINGS_DEMO_MODE')->exists());
    }

    public function test_el_dominio_de_las_cuentas_demo_es_configurable(): void
    {
        config(['brand.demo_email_domain' => 'clinica-x.demo']);
        $this->seedDemo();

        $this->assertTrue(User::where('email', 'admin@clinica-x.demo')->where('is_demo', true)->exists());
        $this->assertFalse(User::where('email', 'like', '%@exclierad.test')->exists());

        $this->post('/demo-login', ['profile' => 'direccion'])->assertRedirect();
        $this->assertAuthenticatedAs(User::where('email', 'admin@clinica-x.demo')->first());
    }

    public function test_una_base_en_vivo_no_vuelve_a_demostracion_desde_la_pantalla(): void
    {
        $this->seedDemo();
        $realAdmin = User::create([
            'name' => 'Directora', 'email' => 'direccion@clinica.mx', 'password' => 'clave-real-123',
            'role' => UserRole::ADMIN, 'branch_id' => Branch::first()->id,
        ]);
        $this->goLive();

        $this->actingAs($realAdmin)->put('/configuracion/demo', ['clinic_live' => false, 'quick_access_enabled' => true, 'confirmation' => 'CONFIRMO'])
            ->assertSessionHasErrors('clinic_live');
        $this->assertTrue(DemoAccess::clinicLive());

        // Por consola sí, solo con --confirmo, y queda auditado.
        $this->artisan('exclierad:volver-a-demo')->assertFailed();
        $this->assertTrue(DemoAccess::clinicLive());
        $this->artisan('exclierad:volver-a-demo', ['--confirmo' => true])->assertSuccessful();
        $this->assertFalse(DemoAccess::clinicLive());
        $this->assertTrue(AuditLog::where('action', 'SETTINGS_DEMO_MODE')->where('user_agent', 'artisan')->exists());
    }

    public function test_solo_el_admin_cambia_el_modo_demostracion(): void
    {
        $this->seedDemo();
        $recepcion = User::where('email', 'recepcion@exclierad.test')->firstOrFail();

        $this->actingAs($recepcion)->put('/configuracion/demo', ['clinic_live' => true, 'quick_access_enabled' => false, 'confirmation' => 'CONFIRMO'])
            ->assertForbidden();
        $this->assertFalse(DemoAccess::clinicLive());
    }

    // ── Seeders ─────────────────────────────────────────────────────────────────

    public function test_con_clinic_live_los_seeders_demo_no_siembran_nada(): void
    {
        $this->goLive();

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, User::count(), 'Con la base en vivo no se siembran cuentas demo.');
        $this->assertSame(0, Branch::count(), 'Con la base en vivo no se siembra el catálogo demo.');
        $this->assertSame(0, Patient::count());
        $this->assertSame(0, Study::count());
        $this->assertTrue(DemoAccess::clinicLive(), 'Ningún seeder apaga clinic_live.');
    }

    public function test_feature_flags_seeder_solo_pone_defaults_que_faltan(): void
    {
        Setting::set('quirofano_enabled', true);
        Setting::set(DemoAccess::QUICK_ACCESS, false);

        $this->seed(FeatureFlagsSeeder::class);
        Setting::flushCache();

        $this->assertTrue((bool) Setting::get('quirofano_enabled'), 'No debe apagar una bandera existente.');
        $this->assertFalse((bool) Setting::get(DemoAccess::QUICK_ACCESS), 'No debe encender una bandera existente.');
        $this->assertFalse((bool) Setting::get('expediente_qx_enabled', true), 'Las banderas que faltan nacen apagadas.');
        $this->assertFalse((bool) Setting::get(DemoAccess::CLINIC_LIVE, true));
    }

    public function test_cada_perfil_apunta_a_una_cuenta_demo_sembrada(): void
    {
        $emails = array_column(DemoUsersSeeder::ACCOUNTS, 'email');
        foreach (DemoAccess::PROFILES as $key => $profile) {
            $this->assertContains($profile['email'], $emails, "El perfil {$key} no tiene cuenta demo en DemoUsersSeeder.");
        }
    }
}
