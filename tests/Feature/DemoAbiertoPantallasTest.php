<?php

namespace Tests\Feature;

use App\Models\PacsStudy;
use App\Models\Setting;
use App\Support\DemoAccess;
use App\Support\DemoImageCredits;
use App\Support\PublicDemoNotice;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\DemoUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Demo abierto, lo que ve el visitante: botón «Entrar al demo» con el perfil recomendado, aviso en toda la app con
 * la próxima limpieza, créditos de las imágenes y el nodo DICOM del demo. Fuera del demo público nada de esto existe.
 */
class DemoAbiertoPantallasTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoCatalogSeeder::class);
        $this->seed(DemoUsersSeeder::class);
        Setting::flushCache();
        $this->dir = sys_get_temp_dir().'/demo-base-pantallas-'.uniqid();
        config(['demo.restablecer.dir' => $this->dir, 'demo.restablecer.base' => ':memory:', 'demo.restablecer.pacs' => ['url' => '', 'user' => '', 'password' => '']]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        @unlink($this->dir.'.estado.json');
        parent::tearDown();
    }

    public function test_sin_demo_publico_la_pantalla_de_acceso_queda_como_antes(): void
    {
        $this->get('/login')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Auth/Login')
            ->where('demoRecommended', null)->where('demoPublico', null)->has('demoProfiles'));
        $this->get('/creditos-imagenes')->assertNotFound();
        $this->getJson('/demo/estado')->assertOk()->assertExactJson(['activo' => false]);
    }

    public function test_con_demo_publico_el_boton_entra_con_el_perfil_recomendado_y_avisa_la_limpieza(): void
    {
        config(['demo.publico' => true, 'demo.publico_perfil' => 'medico']);
        $this->artisan('demo:restablecer --capturar')->assertSuccessful();

        $this->get('/login')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Auth/Login')
            ->where('demoRecommended', 'medico')
            ->where('demoPublico.creditos_url', '/creditos-imagenes')
            ->where('demoPublico.horas', 24)
            ->where('demoPublico.proxima_texto', fn ($t) => is_string($t) && str_contains($t, 'a las'))
            ->where('demoPublico.corto', fn ($t) => str_contains($t, 'datos ficticios') && str_contains($t, 'No captures datos reales')));

        // El botón manda la clave del perfil; el servidor resuelve la cuenta (sin correo ni contraseña en el navegador).
        $this->post('/demo-login', ['profile' => 'medico'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs(DemoAccess::accountFor('medico'));
        // Y el aviso sigue en toda la app.
        $this->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('demoPublico.creditos_url', '/creditos-imagenes'));
    }

    public function test_texto_de_la_proxima_limpieza(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-19 10:00', 'America/Mexico_City'));
        $this->assertSame('hoy a las 18:40', PublicDemoNotice::when(CarbonImmutable::parse('2026-11-19 18:40', 'America/Mexico_City')));
        $this->assertSame('mañana a las 04:00', PublicDemoNotice::when(CarbonImmutable::parse('2026-11-20 04:00', 'America/Mexico_City')));
        $this->assertSame('el 21 de noviembre a las 04:00', PublicDemoNotice::when(CarbonImmutable::parse('2026-11-21 04:00', 'America/Mexico_City')));
    }

    public function test_creditos_de_las_imagenes_con_licencia_y_cita_de_cada_coleccion(): void
    {
        config(['demo.publico' => true]);
        $res = $this->get('/creditos-imagenes')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        foreach (DemoImageCredits::collections() as $c) {
            $res->assertSee($c['coleccion'])->assertSee($c['doi']);
        }
        $res->assertSee('CC BY 4.0')->assertSee('CC BY 3.0')->assertSee('The Cancer Imaging Archive')->assertSee('Imaging Data Commons');
        $this->assertStringNotContainsString('—', $res->getContent());
        // Desde el aviso (estado del visor) se llega a ella.
        $this->getJson('/demo/estado')->assertOk()->assertJsonPath('activo', true)->assertJsonPath('creditos_url', '/creditos-imagenes');
    }

    public function test_nodo_dicom_apagado_da_404_y_encendido_muestra_conexion_y_llegadas(): void
    {
        $this->actingAs(DemoAccess::accountFor('tecnico'));
        $this->get('/demo/nodo-dicom')->assertNotFound();

        config(['demo.publico' => true, 'demo.nodo_dicom.activo' => true, 'demo.nodo_dicom.host' => 'rad.ejemplo.test', 'demo.nodo_dicom.puerto' => 11112]);
        PacsStudy::create(['orthanc_id' => 'aaaaaaaa-11111111-22222222-33333333-44444444', 'study_instance_uid' => '1.2.3.1', 'dicom_patient_name' => 'NOMBRE^QUE^NO^SE^MUESTRA',
            'modalities' => 'CT', 'source_aet' => 'ESTACION1', 'instances_count' => 3, 'series_count' => 1, 'state' => PacsStudy::REVIEW]);
        $this->get('/demo/nodo-dicom')->assertOk()->assertInertia(fn (Assert $p) => $p->component('DemoNodoDicom')
            ->where('conexion.aet', 'EXCLIEDEMO')->where('conexion.puerto', 11112)
            ->has('llegadas', 1)->where('llegadas.0.aet', 'ESTACION1')->missing('llegadas.0.nombre'));
        $this->assertStringNotContainsString('NOMBRE^QUE^NO^SE^MUESTRA', $this->get('/demo/nodo-dicom')->getContent());
        $this->get('/login'); // sin efecto: solo asegura que la sesión sigue
        $this->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('demoPublico.nodo_url', '/demo/nodo-dicom'));
    }

    /** Textos que ve el visitante: sin guiones largos (se leen como texto hecho por IA). */
    public function test_los_textos_nuevos_del_demo_no_llevan_guiones_largos(): void
    {
        foreach (['resources/js/Components/PublicDemoNotice.vue', 'resources/js/Pages/DemoNodoDicom.vue', 'resources/views/demo/creditos.blade.php',
            'public/ohif/exclie/demo-aviso.js', 'app/Support/PublicDemoNotice.php', 'app/Support/DemoImageCredits.php'] as $f) {
            $this->assertStringNotContainsString('—', (string) file_get_contents(base_path($f)), $f);
        }
        $login = (string) file_get_contents(base_path('resources/js/Pages/Auth/Login.vue'));
        $demoBlock = substr($login, strpos($login, '<template v-if="publicDemo">'), 4000);
        $this->assertStringNotContainsString('—', $demoBlock);
    }
}
