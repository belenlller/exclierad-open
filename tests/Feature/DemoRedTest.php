<?php

namespace Tests\Feature;

use App\Domain\Identity\Services\VerificamexCurpService;
use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\Study;
use App\Support\DemoCenters;
use Database\Seeders\CiudadConectadaSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\DemoUsersSeeder;
use Database\Seeders\FeatureFlagsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Red de demostración: el host elige el centro, la leyenda y «Acerca de este demo» solo existen con
 * DEMO_RED, la validación RENAPO se simula sin salir a internet y la ciudad ficticia se siembra igual en
 * cada centro (mismas CURP, verificadas en simulación, ligadas a los StudyInstanceUID del PACS de demo).
 */
class DemoRedTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_host_elige_el_centro_y_nada_fuera_del_sufijo(): void
    {
        $s = '.demo.exclie.com';
        $this->assertSame('centro-norte', DemoCenters::slugForHost('centro-norte.demo.exclie.com', $s));
        $this->assertSame('imagen-sur', DemoCenters::slugForHost('IMAGEN-SUR.demo.exclie.com:443', $s));
        $this->assertSame('radiologia-oriente', DemoCenters::slugForHost('radiologia-oriente.demo.exclie.com.', $s));
        $this->assertNull(DemoCenters::slugForHost('demo.exclie.com', $s));
        $this->assertNull(DemoCenters::slugForHost('a.b.demo.exclie.com', $s));
        $this->assertNull(DemoCenters::slugForHost('centro-norte.demo.exclie.com.evil.test', $s));
        $this->assertNull(DemoCenters::slugForHost('../x.demo.exclie.com', $s));
        $this->assertNull(DemoCenters::slugForHost('centro-norte.demo.exclie.com', ''));
    }

    public function test_al_elegir_centro_se_apaga_putenv_para_que_un_worker_no_mezcle_centros(): void
    {
        $dir = sys_get_temp_dir().'/demo-centros-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($dir);
        File::put("{$dir}/centro-a.env", "DEMO_SLUG=centro-a\n");
        $_SERVER['DEMO_CENTROS_DIR'] = $dir;
        $_SERVER['DEMO_CENTRO'] = 'centro-a';
        // Sin constructor: una Application real reemplazaría la instancia global del contenedor de la prueba.
        $app = $this->getMockBuilder(\Illuminate\Foundation\Application::class)->disableOriginalConstructor()
            ->onlyMethods(['useEnvironmentPath', 'loadEnvironmentFrom', 'useStoragePath'])->getMock();
        $app->expects($this->once())->method('useEnvironmentPath')->with($dir)->willReturnSelf();
        $app->expects($this->once())->method('loadEnvironmentFrom')->with('centro-a.env')->willReturnSelf();

        try {
            $this->assertSame('centro-a', DemoCenters::select($app));
            $putenv = (new \ReflectionProperty(\Illuminate\Support\Env::class, 'putenv'))->getValue();
            $this->assertFalse($putenv, 'Con putenv, un worker de PHP-FPM heredaría las variables del centro anterior.');
        } finally {
            \Illuminate\Support\Env::enablePutenv();
            unset($_SERVER['DEMO_CENTROS_DIR'], $_SERVER['DEMO_CENTRO']);
            File::deleteDirectory($dir);
        }
    }

    public function test_sin_demo_red_no_hay_leyenda_ni_pagina_acerca(): void
    {
        config(['demo.red' => false]);
        $this->get('/acerca-del-demo')->assertNotFound();
        $this->get('/login')->assertDontSee('Demostración no oficial');
    }

    public function test_con_demo_red_la_leyenda_va_en_el_login_y_la_pagina_acerca_responde(): void
    {
        config([
            'demo.red' => true,
            'demo.privacy_email' => 'privacidad@exclie.com',
            'demo.dicom_credits' => 'CMMD|CC BY 4.0|https://www.cancerimagingarchive.net/collection/cmmd/',
            'services.verificamex.simulated' => true,
        ]);

        $this->get('/login')->assertOk()
            ->assertSee('Demostración no oficial')
            ->assertSee('privacidad@exclie.com')
            ->assertSee('Acerca de este demo');

        $this->get('/acerca-del-demo')->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('todos los pacientes, médicos', false)
            ->assertSee('Validación de CURP con RENAPO simulada en esta demostración')
            ->assertSee('CMMD')
            ->assertSee('CC BY 4.0');
    }

    public function test_renapo_simulado_no_sale_a_internet_y_revisa_el_digito(): void
    {
        Http::fake();
        config(['services.verificamex.simulated' => true, 'services.verificamex.token' => 'no-se-usa']);
        $svc = app(VerificamexCurpService::class);

        $ok = $svc->validate('IAQL740311MCHBNR04');
        $this->assertSame('valid', $ok['status']);
        $this->assertSame('Validación de CURP con RENAPO simulada en esta demostración', $ok['message']);
        $this->assertSame('1974-03-11', $ok['citizen']['birth_date']); // formato del campo de fecha (no lo vacía)
        $this->assertSame('F', $ok['citizen']['sex']);

        $this->assertSame('invalid', $svc->validate('IAQL740311MCHBNR05')['status']); // dígito verificador malo
        Http::assertNothingSent();
    }

    public function test_la_ciudad_ficticia_se_siembra_con_curp_verificada_y_dicom_ligado(): void
    {
        \Illuminate\Support\Facades\Storage::fake(\App\Support\UserSignature::DISK); // la firma ficticia no toca el disco real
        config([
            'demo.ciudad_json' => base_path('tests/Fixtures/demo-red/ciudad-conectada.json'),
            'demo.ciudad_manifest' => base_path('tests/Fixtures/demo-red/estudios-demo.json'),
        ]);
        $this->seed([FeatureFlagsSeeder::class, DemoCatalogSeeder::class, DemoUsersSeeder::class]);
        $this->seed(CiudadConectadaSeeder::class);
        $this->seed(CiudadConectadaSeeder::class); // idempotente

        $this->assertSame(8, Patient::query()->whereNotNull('curp_verified_at')->count());
        $lorena = Patient::query()->where('curp', 'IAQL740311MCHBNR04')->firstOrFail();
        $this->assertSame('Lorena', $lorena->first_name); // mismo formato que los demás expedientes

        // El radiólogo demo firma con una firma ficticia y la interpretación trae técnica e impresión.
        $radiologo = \App\Models\User::query()->where('is_demo', true)->where('role', \App\Enums\UserRole::MEDICO)->first();
        $this->assertTrue(\App\Support\UserSignature::exists($radiologo));
        $interp = Interpretation::query()->whereIn('study_id', $lorena->studies()->pluck('id'))->first();
        $this->assertNotEmpty($interp->tecnica);
        $this->assertNotEmpty($interp->impresion);

        $conDicom = Study::query()->whereNotNull('pacs_study_uid')->count();
        $this->assertGreaterThanOrEqual(5, $conDicom);
        $this->assertSame($conDicom, Study::query()->whereNotNull('pacs_study_uid')->distinct()->count('pacs_study_uid'));
        $this->assertTrue(Study::query()->where('pacs_study_uid', '1.2.826.0.1.3680043.10.999.1')->exists());

        // Pendientes de interpretar: obstétrico (pac-04) y tórax laboral (pac-08); el resto aprobado.
        $pac04 = Patient::query()->where('curp', 'CABI971205MCHRRT08')->first();
        $this->assertFalse(Interpretation::query()->whereIn('study_id', $pac04->studies()->pluck('id'))->exists());
        $this->assertTrue(Interpretation::query()->whereIn('study_id', $lorena->studies()->pluck('id'))->whereNotNull('approved_at')->exists());
    }

    public function test_cada_estudio_de_la_ciudad_queda_solo_en_su_centro_y_el_neutral_los_tiene_todos(): void
    {
        \Illuminate\Support\Facades\Storage::fake(\App\Support\UserSignature::DISK); // la firma ficticia no toca el disco real
        config([
            'demo.ciudad_json' => base_path('tests/Fixtures/demo-red/ciudad-conectada.json'),
            'demo.ciudad_manifest' => base_path('tests/Fixtures/demo-red/estudios-demo.json'),
            'demo.ciudad_asignacion' => 'pac-01=centro-norte, pac-03=imagen-sur, *=rad',
            'demo.slug' => 'centro-norte',
        ]);
        $this->seed([FeatureFlagsSeeder::class, DemoCatalogSeeder::class, DemoUsersSeeder::class, CiudadConectadaSeeder::class]);

        $this->assertSame(8, Patient::query()->whereNotNull('curp_verified_at')->count()); // las personas, en todos
        $this->assertSame(1, Study::query()->whereNotNull('pacs_study_uid')->count());       // solo la mastografía
        $lorena = Patient::query()->where('curp', 'IAQL740311MCHBNR04')->firstOrFail();
        $this->assertSame(1, $lorena->studies()->count());

        $this->assertTrue(CiudadConectadaSeeder::tocaAqui(['*' => 'rad'], 'pac-05', 'rad'));
        $this->assertFalse(CiudadConectadaSeeder::tocaAqui(['pac-05' => 'centro-poniente'], 'pac-05', 'imagen-sur'));
        $this->assertTrue(CiudadConectadaSeeder::tocaAqui([], 'pac-05', 'cualquiera'));
    }

    public function test_todo_pdf_del_demo_lleva_marca_de_agua_y_fuera_del_demo_no(): void
    {
        $html = '<html><body><p>Informe de prueba</p></body></html>';
        config(['demo.red' => false]);
        $sin = \App\Support\Impresos\Pdf::fromHtml($html)->output();
        config(['demo.red' => true]);
        $con = \App\Support\Impresos\Pdf::fromHtml($html)->output();
        $conSinNumeros = \App\Support\Impresos\Pdf::fromHtml($html, pageNumbers: false)->output();

        $this->assertStringStartsWith('%PDF', $con);
        $this->assertGreaterThan(strlen($sin) + 200, strlen($con), 'La marca de agua no se dibujó.');
        $this->assertGreaterThan(strlen($sin) - 400, strlen($conSinNumeros));
    }

    public function test_en_demo_el_membrete_solo_lleva_logo_y_nombre_y_el_pie_la_leyenda_del_plan(): void
    {
        config([
            'brand.clinic_name' => 'Centro de Prueba', 'brand.address' => 'Calle Real 123', 'brand.contact_phone' => '614 000 0000',
            'brand.contact_email' => 'contacto@centro.test', 'brand.legal_footer' => 'Documento clínico oficial NOM-004', 'demo.red' => true,
        ]);
        $doc = \App\Support\Impresos\PrintBrand::for();
        $this->assertSame('Centro de Prueba', $doc->name());
        $this->assertSame('', $doc->contactLine());
        $this->assertSame('', $doc->legalLine());
        $this->assertSame([], $doc->sanitaryLines());
        $this->assertStringStartsWith('DEMOSTRACIÓN: SIN VALIDEZ CLÍNICA NI OFICIAL', $doc->get('legal_footer'));
        $this->assertStringNotContainsString('oficial NOM-004', $doc->get('legal_footer'));
        $this->assertStringContainsString('todos los pacientes, médicos, estudios y resultados son ficticios', $doc->privacyLine());
        $this->assertSame('DEMOSTRACIÓN: SIN VALIDEZ CLÍNICA NI OFICIAL', \App\Support\Impresos\Pdf::DEMO_WATERMARK);

        config(['demo.red' => false]); // fuera del demo, el membrete real de la instalación
        $this->assertStringContainsString('Calle Real 123', \App\Support\Impresos\PrintBrand::for()->contactLine());
    }

    public function test_la_historia_sembrada_es_coherente_entre_estudio_e_informe(): void
    {
        config(['demo.volume_patients' => 25]);
        $this->seed([FeatureFlagsSeeder::class, DemoCatalogSeeder::class, DemoUsersSeeder::class, \Database\Seeders\DemoDataSeeder::class]);

        // «Para entrega» solo con informe aprobado y firmado (si no, el PDF da 404 o sale como borrador).
        foreach (Study::query()->where('status', \App\Enums\StudyStatus::PARA_ENTREGA)->get() as $study) {
            $this->assertTrue(Interpretation::query()->where('study_id', $study->id)->where('status', 11)->whereNotNull('approved_at')->exists(),
                "Estudio {$study->id} «Para entrega» sin informe aprobado");
        }
        // Un borrador nunca trae fecha de aprobación.
        $this->assertSame(0, Interpretation::query()->where('status', '!=', 11)->whereNotNull('approved_at')->count());
        // Realizó el estudio: siempre un técnico.
        $roles = \App\Models\User::query()->whereIn('id', Study::query()->whereNotNull('technician_id')->pluck('technician_id'))->pluck('role')->map(fn ($r) => $r->value ?? $r)->unique()->values()->all();
        $this->assertSame([\App\Enums\UserRole::TECNICO->value], $roles);
    }

    public function test_los_textos_sembrados_corresponden_al_estudio(): void
    {
        $abdomen = \Database\Seeders\Concerns\DemoReportTexts::for('RX', 'Radiografía de abdomen de pie');
        $this->assertStringContainsString('gas intestinal', $abdomen['text']); // no «fractura» del pie
        $this->assertStringContainsString('fractura', \Database\Seeders\Concerns\DemoReportTexts::for('RX', 'Radiografía de pie AP')['text']);
        $this->assertStringContainsString('Parénquima cerebral', \Database\Seeders\Concerns\DemoReportTexts::for('TC', 'Tomografía de cráneo simple')['text']);
    }

    public function test_un_demo_rearmado_conserva_las_credenciales_fhir_de_quien_lo_consume(): void
    {
        config(['fhir.enabled' => true]);
        $archivo = sys_get_temp_dir().'/fhir-cred-'.bin2hex(random_bytes(4));
        $this->artisan('fhir:cliente', ['nombre' => 'Exclie EMR demo', '--secreto-a' => $archivo])->assertSuccessful();
        $cred = parse_ini_file($archivo, false, INI_SCANNER_RAW);

        \App\Models\FhirClient::query()->delete(); // la base del demo se rehízo
        $this->artisan('fhir:cliente', ['nombre' => 'Exclie EMR demo', '--restaurar-de' => $archivo])
            ->doesntExpectOutputToContain($cred['client_secret'])->assertSuccessful();

        $this->post('/fhir/r4/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $cred['client_id'], 'client_secret' => $cred['client_secret']])
            ->assertOk()->assertJsonPath('token_type', 'Bearer');
        @unlink($archivo);
    }

    public function test_demo_red_centro_escribe_variables_privadas_sin_imprimir_secretos(): void
    {
        $dir = sys_get_temp_dir().'/demo-red-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($dir);
        File::put("{$dir}/comun.env", "DB_PASSWORD=\"secreto-de-prueba\"\nPACS_ORTHANC_URL=\"http://127.0.0.1:9181\"\n");

        $this->artisan('demo:red-centro', ['slug' => 'centro-prueba', '--centros' => $dir, '--comun' => "{$dir}/comun.env", '--tipo' => 'mixto'])
            ->doesntExpectOutputToContain('secreto-de-prueba')
            ->assertSuccessful();

        $archivo = "{$dir}/centro-prueba.env";
        $this->assertSame('0600', substr(sprintf('%o', fileperms($archivo)), -4));
        $env = \Dotenv\Dotenv::parse(File::get($archivo));
        $this->assertSame('demo_rad_centro_prueba', $env['DB_DATABASE']);
        $this->assertSame('https://centro-prueba.demo.exclie.com', $env['APP_URL']);
        $this->assertSame('https://lab-centro-prueba.demo.exclie.com', $env['DEMO_LAB_URL']);
        $this->assertSame('true', $env['DEMO_RED']);
        $this->assertSame('demo', $env['FHIR_CONSENT_MODE']);
        $this->assertSame('secreto-de-prueba', $env['DB_PASSWORD']);
        $this->assertNotSame('', $env['DEMO_USERS_PASSWORD']);
        $this->assertDirectoryExists("{$dir}/centro-prueba/storage/framework/views");

        // Con paquete: la marca entra y de las fuentes solo se publican las URL (no las notas internas).
        $this->artisan('demo:red-centro', ['slug' => 'centro-prueba', '--centros' => $dir,
            '--paquete' => base_path('tests/Fixtures/demo-red/paquete-prueba')])->assertSuccessful();
        $conPaquete = \Dotenv\Dotenv::parse(File::get($archivo));
        $this->assertSame('Centro de Imagen Prueba', $conPaquete['BRAND_CLINIC_NAME']);
        $this->assertSame('Sitio web: https://ejemplo.test/ | Redes: https://www.facebook.com/ejemplo.prueba/', $conPaquete['DEMO_FUENTES']);
        $this->assertSame('', $conPaquete['BRAND_CONTACT_PHONE']);              // sin teléfono real del centro
        $this->assertSame('privacidad@exclie.com', $conPaquete['BRAND_CONTACT_EMAIL']);
        $this->assertStringStartsWith('DEMOSTRACIÓN SIN VALIDEZ CLÍNICA', $conPaquete['BRAND_LEGAL_FOOTER']);
        File::delete(config_path('brands/centro-prueba.json'));
        File::deleteDirectory(public_path('brands/centro-prueba'));

        // Volver a correrlo conserva la llave y la contraseña de las cuentas demo.
        $this->artisan('demo:red-centro', ['slug' => 'centro-prueba', '--centros' => $dir])->assertSuccessful();
        $otra = \Dotenv\Dotenv::parse(File::get($archivo));
        $this->assertSame($env['APP_KEY'], $otra['APP_KEY']);
        $this->assertSame($env['DEMO_USERS_PASSWORD'], $otra['DEMO_USERS_PASSWORD']);

        File::deleteDirectory($dir);
    }
}
