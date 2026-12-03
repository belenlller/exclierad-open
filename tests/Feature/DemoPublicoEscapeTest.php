<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Middleware\DemoPublicoBloqueaConfiguracion;
use App\Models\Setting;
use App\Models\User;
use App\Support\DemoAccess;
use App\Support\PublicDemo;
use App\Support\UploadQuota;
use App\Support\UsageLimits;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\DemoUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Demo público: ningún visitante sale del demo ni lo estropea para los demás (segunda revisión de seguridad
 * 2.0). Es la prueba DemoPublicoEscapeTest de la revisión, invertida: antes del arreglo, el acceso rápido
 * «Dirección» daba de alta un Administrador normal (sin `is_demo`, sin topes) y declaraba la base «en vivo»
 * para todos. Ahora, con DEMO_PUBLICO=true, cuentas, permisos y configuración de la instalación dan 403
 * (DemoPublicoBloqueaConfiguracion) y los topes aplican a toda cuenta que no esté en DEMO_PUBLICO_ADMINS.
 * Datos ficticios.
 */
class DemoPublicoEscapeTest extends TestCase
{
    use RefreshDatabase;

    private const MENSAJE = 'En la demostración pública esta acción está deshabilitada.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoCatalogSeeder::class);
        $this->seed(DemoUsersSeeder::class);
        Setting::flushCache();
        config(['demo.publico' => true, 'demo.publico_admins' => []]);
    }

    public function test_direccion_no_crea_una_cuenta_propia_ni_apaga_el_demo_para_todos(): void
    {
        // 1) Visitante anónimo: acceso rápido «Dirección», sin contraseña.
        $this->post('/demo-login', ['profile' => 'direccion'])->assertRedirect('/dashboard');
        $demoAdmin = DemoAccess::accountFor('direccion');
        $this->assertAuthenticatedAs($demoAdmin);
        $perfiles = array_column(DemoAccess::profilesForLogin(), 'key');

        // 2) El alta de una cuenta propia, Administrador, con contraseña: 403 y nada creado.
        $this->post('/configuracion/usuarios', [
            'name' => 'Visitante X', 'username' => 'visitante.x', 'password' => 'Clave-ficticia-1',
            'role' => UserRole::ADMIN->value, 'branch_id' => $demoAdmin->branch_id,
            'show_kpis' => true, 'active' => true,
        ])->assertForbidden();
        $this->post('/catalogs/users', [
            'name' => 'Visitante Y', 'username' => 'visitante.y', 'password' => 'Clave-ficticia-1',
            'role' => UserRole::ADMIN->value, 'branch_id' => $demoAdmin->branch_id,
        ])->assertForbidden();
        $this->assertFalse(User::whereIn('username', ['visitante.x', 'visitante.y'])->exists());

        // 3) El interruptor demo / en vivo y los accesos rápidos: 403, la base sigue en demostración.
        $this->put('/configuracion/demo', ['clinic_live' => true, 'quick_access_enabled' => true, 'confirmation' => 'CONFIRMO'])
            ->assertForbidden();
        $this->put('/configuracion/demo', ['clinic_live' => false, 'quick_access_enabled' => false])
            ->assertForbidden();
        Setting::flushCache();
        $this->assertFalse(DemoAccess::clinicLive());
        $this->assertSame($perfiles, array_column(DemoAccess::profilesForLogin(), 'key'));

        // 4) Los demás visitantes siguen entrando.
        auth()->logout();
        $this->post('/demo-login', ['profile' => 'medico'])->assertRedirect('/dashboard');
    }

    public function test_direccion_no_desactiva_ni_renombra_las_cuentas_demo(): void
    {
        $this->post('/demo-login', ['profile' => 'direccion']);
        $medico = DemoAccess::accountFor('medico');

        $this->post('/configuracion/usuarios', [
            'id' => $medico->id, 'name' => 'Texto que verán todos', 'email' => $medico->email,
            'role' => $medico->role->value, 'branch_id' => $medico->branch_id, 'show_kpis' => false, 'active' => false,
        ])->assertForbidden();
        $this->post("/catalogs/users/{$medico->id}/pin", ['pin' => '0000'])->assertForbidden();

        $medico->refresh();
        $this->assertTrue((bool) $medico->active);
        $this->assertNotSame('Texto que verán todos', $medico->name);
        $this->assertContains('medico', array_column(DemoAccess::profilesForLogin(), 'key'));
    }

    public function test_una_cuenta_demo_no_cambia_su_correo_y_su_perfil_no_desaparece_del_acceso_rapido(): void
    {
        // El acceso rápido busca la cuenta demo por su correo: cambiarlo la sacaría del login para todos.
        $this->post('/demo-login', ['profile' => 'direccion']);
        $this->put('/configuracion/perfil', ['email' => 'otro@ejemplo.test'])->assertForbidden();
        $this->put('/configuracion/contrasena', [
            'current_password' => 'password', 'password' => 'Otra-clave-1', 'password_confirmation' => 'Otra-clave-1',
        ])->assertForbidden();
        $this->assertContains('direccion', array_column(DemoAccess::profilesForLogin(), 'key'));
    }

    public function test_cada_ruta_cubierta_da_403_a_una_cuenta_demo(): void
    {
        $this->post('/demo-login', ['profile' => 'direccion']);
        $fallas = [];
        foreach ($this->rutasCubiertas() as $name => $route) {
            $uri = '/'.preg_replace('/\{[^}]+\}/', '999999', $route->uri());
            $method = $this->metodoDeEscritura($route);
            $res = $this->json($method, $uri, []);
            if ($res->getStatusCode() !== 403 || $res->json('message') !== self::MENSAJE) {
                $fallas[] = "{$method} {$uri} ({$name}) → {$res->getStatusCode()}";
            }
        }
        $this->assertSame([], $fallas);

        // Las pantallas se siguen viendo (solo lectura) y avisan.
        $this->get('/configuracion')->assertOk()->assertInertia(fn ($p) => $p->where('publicDemoNotice', true));
        $this->get('/dashboard')->assertOk()->assertInertia(fn ($p) => $p->where('publicDemoNotice', false));
    }

    public function test_las_rutas_de_configuracion_y_cuentas_estan_todas_cubiertas(): void
    {
        // Una ruta de escritura nueva en estas zonas falla aquí hasta que se decide si va en la lista.
        $zonas = ['configuracion/', 'integraciones/', 'dicom/', 'emisores/', 'catalogs/users', 'catalogs/branches', 'documentoslegales', 'ai-credits/'];
        $sinCubrir = [];
        foreach (Route::getRoutes() as $route) {
            if ($this->metodoDeEscritura($route) === null) {
                continue;
            }
            foreach ($zonas as $zona) {
                if (str_starts_with($route->uri(), $zona) && ! in_array($route->getName(), DemoPublicoBloqueaConfiguracion::BLOQUEADAS, true)) {
                    $sinCubrir[] = $route->uri();
                }
            }
        }
        $this->assertSame([], $sinCubrir);
        // Y la lista no tiene nombres que no existan.
        $this->assertSame(count(DemoPublicoBloqueaConfiguracion::BLOQUEADAS), count($this->rutasCubiertas()));
    }

    public function test_lo_demas_del_demo_sigue_abierto(): void
    {
        $this->post('/demo-login', ['profile' => 'direccion']);
        // Una escritura de datos del demo (no de configuración) no pasa por el candado.
        $res = $this->post('/dashboard/widgets', ['widgets' => []]);
        $this->assertNotSame(403, $res->getStatusCode());
    }

    public function test_via_indirecta_toda_cuenta_fuera_de_la_lista_lleva_topes_y_candado(): void
    {
        // Una cuenta normal (sin `is_demo`) que ya existía o que entró por consola: con DEMO_PUBLICO no es
        // dueña de la instalación salvo que esté en DEMO_PUBLICO_ADMINS.
        $propia = User::create([
            'name' => 'Administración real', 'username' => 'admin.real', 'email' => 'admin.real@test.local',
            'password' => bcrypt('Clave-ficticia-1'), 'role' => UserRole::ADMIN->value, 'active' => true,
            'branch_id' => DemoAccess::accountFor('direccion')->branch_id,
        ]);

        $limits = UsageLimits::for($propia);
        $this->assertTrue($limits->demo);
        $this->assertSame(50, $limits->importMb);
        // Demo abierto: capturas y «Adjuntar DICOM» encendidos, pero con los topes de visitante.
        $this->assertSame(40, $limits->viewerCaptureImages);
        $this->assertSame(25 * 1048576, UploadQuota::remaining($propia, UploadQuota::DICOM));
        $this->actingAs($propia)->put('/configuracion/region', ['country' => 'MX', 'language' => 'es'])->assertForbidden();
        $this->actingAs($propia)->put('/configuracion/demo', ['clinic_live' => true, 'quick_access_enabled' => true, 'confirmation' => 'CONFIRMO'])
            ->assertForbidden();

        // En la lista: topes normales y configura la instalación.
        config(['demo.publico_admins' => ['Admin.Real']]);
        $this->assertFalse(PublicDemo::appliesTo($propia));
        $this->assertFalse(UsageLimits::for($propia)->demo);
        $this->assertTrue(UploadQuota::allows($propia, UploadQuota::DICOM));
        $this->assertSame(PHP_INT_MAX, UploadQuota::remaining($propia, UploadQuota::DICOM));
        $this->actingAs($propia)->put('/configuracion/region', ['country' => 'MX', 'language' => 'es'])
            ->assertRedirect()->assertSessionHasNoErrors();

        // Sin DEMO_PUBLICO no cambia nada para nadie.
        config(['demo.publico' => false, 'demo.publico_admins' => []]);
        $this->assertFalse(PublicDemo::appliesTo($propia));
        $this->assertFalse(PublicDemo::appliesTo(DemoAccess::accountFor('direccion')));
    }

    public function test_una_cuenta_demo_nunca_es_administrador_real_aunque_este_en_la_lista(): void
    {
        $demoAdmin = DemoAccess::accountFor('direccion');
        $demoAdmin->forceFill(['username' => 'direccion.demo'])->save();
        config(['demo.publico_admins' => ['direccion.demo']]);

        $this->assertTrue(PublicDemo::appliesTo($demoAdmin));
        $this->actingAs($demoAdmin)->put('/configuracion/region', ['country' => 'MX', 'language' => 'es'])->assertForbidden();
    }

    /** @return array<string, \Illuminate\Routing\Route> */
    private function rutasCubiertas(): array
    {
        $out = [];
        foreach (Route::getRoutes() as $route) {
            if (in_array($route->getName(), DemoPublicoBloqueaConfiguracion::BLOQUEADAS, true) && $this->metodoDeEscritura($route) !== null) {
                $out[$route->getName()] = $route;
            }
        }

        return $out;
    }

    private function metodoDeEscritura(\Illuminate\Routing\Route $route): ?string
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $m) {
            if (in_array($m, $route->methods(), true)) {
                return $m;
            }
        }

        return null;
    }
}
