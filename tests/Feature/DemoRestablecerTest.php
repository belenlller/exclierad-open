<?php

namespace Tests\Feature;

use App\Domain\Demo\DemoReset;
use App\Domain\Demo\DemoSnapshot;
use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use App\Support\DemoAccess;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\DemoUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Limpieza periódica del demo público (demo:restablecer): restablece lo que agregan los visitantes, respeta lo
 * sembrado y las cuentas, y se niega a correr fuera del demo. Datos ficticios; el PACS es un Orthanc simulado.
 */
class DemoRestablecerTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    /** Qué responde el Orthanc simulado: 'coleccion', 'visitantes' u 'otro'. */
    private string $orthanc = 'coleccion';

    /** Nombre (`Name` de /system) del Orthanc simulado. */
    private string $orthancName = 'EXCLIERAD-DEMO';

    /** @var list<string> */
    private array $deleted = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoCatalogSeeder::class);
        $this->seed(DemoUsersSeeder::class);
        Setting::flushCache();
        $this->dir = sys_get_temp_dir().'/demo-base-'.uniqid();
        config([
            'demo.publico' => true,
            'demo.restablecer.base' => ':memory:',
            'demo.restablecer.dir' => $this->dir,
            'demo.restablecer.horas' => 24,
            'demo.restablecer.pacs' => ['url' => '', 'user' => '', 'password' => ''],
            'cache.default' => 'array',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        File::deleteDirectory($this->dir.'.anterior');
        @unlink($this->dir.'.estado.json');
        @unlink($this->dir.'.estado.json.lock');
        File::deleteDirectory(storage_path('app/private/documentos/demo-prueba'));
        parent::tearDown();
    }

    private function patient(string $name, string $birth = '1980-02-03'): Patient
    {
        return Patient::create(['first_name' => $name, 'paternal_last_name' => 'Ficticio', 'maternal_last_name' => 'Prueba',
            'birth_date' => $birth, 'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '5500000000']);
    }

    public function test_restablece_lo_agregado_y_respeta_lo_sembrado_y_las_cuentas(): void
    {
        $sembrado = $this->patient('Sembrada');
        $this->artisan('demo:restablecer --capturar')->assertSuccessful();
        $cuentas = User::orderBy('id')->get(['id', 'email', 'password', 'active'])->toArray();

        // Un visitante cambia lo sembrado, agrega un paciente, sube un archivo y gasta cuota.
        $sembrado->update(['first_name' => 'Texto de un visitante']);
        $nuevo = $this->patient('Nueva de visitante');
        File::ensureDirectoryExists(storage_path('app/private/documentos/demo-prueba'));
        file_put_contents(storage_path('app/private/documentos/demo-prueba/subido.txt'), 'archivo ficticio');
        Cache::put('subidas:archivos:hoy:u1', 999, 3600);

        $this->artisan('demo:restablecer --simular')->assertSuccessful();
        $this->assertSame('Texto de un visitante', $sembrado->fresh()->first_name, 'Simular no cambia nada');

        $this->artisan('demo:restablecer')->assertSuccessful();
        $this->assertSame('Sembrada', $sembrado->fresh()->first_name);
        $this->assertNull(Patient::find($nuevo->id));
        $this->assertFileDoesNotExist(storage_path('app/private/documentos/demo-prueba/subido.txt'));
        $this->assertNull(Cache::get('subidas:archivos:hoy:u1'));
        // Las cuentas no se tocan.
        $this->assertSame($cuentas, User::orderBy('id')->get(['id', 'email', 'password', 'active'])->toArray());
        $this->assertNotNull(DemoAccess::accountFor('direccion'));
        // Y la próxima limpieza queda a 24 horas.
        $this->assertEqualsWithDelta(24 * 60, now()->diffInMinutes(DemoReset::nextAt()), 1);
    }

    public function test_se_niega_fuera_del_demo_y_no_cambia_nada(): void
    {
        $p = $this->patient('Sembrada');
        $this->artisan('demo:restablecer --capturar')->assertSuccessful();
        $p->update(['first_name' => 'Cambio']);

        // Sin DEMO_PUBLICO.
        config(['demo.publico' => false]);
        $this->artisan('demo:restablecer')->assertFailed();
        config(['demo.publico' => true]);
        // Con la base en vivo.
        Setting::set(DemoAccess::CLINIC_LIVE, true);
        Setting::flushCache();
        $this->artisan('demo:restablecer')->assertFailed();
        Setting::set(DemoAccess::CLINIC_LIVE, false);
        Setting::flushCache();
        // Con otra base que la del demo, o sin nombrarla.
        config(['demo.restablecer.base' => 'exclierad_produccion']);
        $this->artisan('demo:restablecer')->assertFailed();
        config(['demo.restablecer.base' => '']);
        $this->artisan('demo:restablecer')->assertFailed();
        $this->artisan('demo:restablecer --capturar')->assertFailed();
        config(['demo.restablecer.base' => ':memory:']);
        // Con una cuenta que no es del demo ni administrador real (señal de uso real).
        $real = User::create(['name' => 'Persona real', 'username' => 'persona.real', 'email' => 'real@test.local', 'password' => bcrypt('x'),
            'role' => UserRole::MEDICO->value, 'active' => true]);
        $this->artisan('demo:restablecer')->assertFailed();
        $this->assertSame('Cambio', $p->fresh()->first_name, 'Nada cambió en ningún intento');
        // Un administrador real del demo (DEMO_PUBLICO_ADMINS) sí se permite.
        config(['demo.publico_admins' => ['persona.real']]);
        $this->artisan('demo:restablecer')->assertSuccessful();
        $this->assertSame('Sembrada', $p->fresh()->first_name);
        $this->assertNotNull(User::find($real->id), 'Las cuentas no se borran');
    }

    public function test_si_toca_solo_corre_pasado_el_intervalo(): void
    {
        $p = $this->patient('Sembrada');
        $this->artisan('demo:restablecer --capturar')->assertSuccessful();
        $p->update(['first_name' => 'Cambio']);

        $this->artisan('demo:restablecer --si-toca')->assertSuccessful();
        $this->assertSame('Cambio', $p->fresh()->first_name);

        $this->travel(25)->hours();
        $this->artisan('demo:restablecer --si-toca')->assertSuccessful();
        $this->assertSame('Sembrada', $p->fresh()->first_name);
        $this->assertFalse(DemoReset::due());
    }

    public function test_las_fechas_se_corren_por_semanas_completas_y_la_de_nacimiento_no(): void
    {
        $study = Study::query()->first() ?? $this->makeStudy();
        $date = CarbonImmutable::parse($study->study_date);
        $p = $this->patient('Sembrada', '1970-01-15');
        $this->artisan('demo:restablecer --capturar')->assertSuccessful();

        $this->travel(17)->days(); // dos semanas y tres días: se corre 14 días
        $this->artisan('demo:restablecer')->assertSuccessful();
        $this->assertSame($date->addDays(14)->toDateString(), CarbonImmutable::parse($study->fresh()->study_date)->toDateString());
        $this->assertSame($date->dayOfWeek, CarbonImmutable::parse($study->fresh()->study_date)->dayOfWeek);
        $this->assertSame('1970-01-15', $p->fresh()->birth_date->toDateString());
        $this->assertSame('2026-11-19 10:00:00', DemoSnapshot::shiftValue('2026-11-19 10:00:00', 0));
        $this->assertSame('2026-12-03 10:00:00.123', DemoSnapshot::shiftValue('2026-11-19 10:00:00.123', 2));
        $this->assertSame('sin fecha', DemoSnapshot::shiftValue('sin fecha', 2));
    }

    private function makeStudy(): Study
    {
        $p = $this->patient('Con estudio');

        return Study::create(['patient_id' => $p->id, 'branch_id' => DemoAccess::accountFor('direccion')->branch_id,
            'payer_id' => \App\Models\Payer::firstOrCreate(['name' => 'Particular de prueba'])->id,
            'study_date' => now()->setTime(9, 30), 'status' => \App\Enums\StudyStatus::AGENDADO]);
    }

    /** Orthanc simulado: la colección sembrada (2 estudios) y, según $this->orthanc, lo que agregan los visitantes u otro PACS. */
    private function fakeOrthanc(): void
    {
        Http::fake(function (HttpRequest $r) {
            if ($r->method() === 'DELETE') {
                $this->deleted[] = (string) parse_url($r->url(), PHP_URL_PATH);

                return Http::response(['RemainingAncestor' => null]);
            }
            [$studies, $series] = $this->orthancContents();

            return match (parse_url($r->url(), PHP_URL_PATH)) {
                '/system' => Http::response(['Name' => $this->orthancName, 'Version' => '1.13.0']),
                '/studies' => Http::response($studies),
                '/series' => Http::response($series),
                default => Http::response([], 404),
            };
        });
    }

    private function orthancContents(): array
    {
        $studies = [
            ['ID' => 'aaaaaaaa-11111111-22222222-33333333-44444444', 'MainDicomTags' => ['StudyInstanceUID' => '1.2.3.1'], 'Series' => ['bbbbbbbb-11111111-22222222-33333333-44444444']],
            ['ID' => 'aaaaaaaa-55555555-66666666-77777777-88888888', 'MainDicomTags' => ['StudyInstanceUID' => '1.2.3.2'], 'Series' => ['bbbbbbbb-55555555-66666666-77777777-88888888']],
        ];
        $series = [
            ['ID' => 'bbbbbbbb-11111111-22222222-33333333-44444444', 'Instances' => ['cccccccc-11111111-22222222-33333333-44444444', 'cccccccc-11111111-22222222-33333333-55555555']],
            ['ID' => 'bbbbbbbb-55555555-66666666-77777777-88888888', 'Instances' => ['cccccccc-55555555-66666666-77777777-88888888']],
        ];
        if ($this->orthanc === 'otro') {
            return [[['ID' => 'eeeeeeee-11111111-22222222-33333333-44444444', 'MainDicomTags' => ['StudyInstanceUID' => '9.9'], 'Series' => []]], []];
        }
        if ($this->orthanc === 'visitantes') {
            // Un estudio que llegó por el nodo DICOM, una serie del visor en un estudio sembrado y una instancia de más.
            $studies[] = ['ID' => 'dddddddd-11111111-22222222-33333333-44444444', 'MainDicomTags' => ['StudyInstanceUID' => '1.2.3.99'], 'Series' => ['dddddddd-55555555-66666666-77777777-88888888']];
            $studies[0]['Series'][] = 'ffffffff-11111111-22222222-33333333-44444444';
            $series[] = ['ID' => 'dddddddd-55555555-66666666-77777777-88888888', 'Instances' => ['dddddddd-99999999-66666666-77777777-88888888']];
            $series[] = ['ID' => 'ffffffff-11111111-22222222-33333333-44444444', 'Instances' => ['ffffffff-99999999-22222222-33333333-44444444']];
            $series[1]['Instances'][] = 'cccccccc-99999999-66666666-77777777-88888888';
        }

        return [$studies, $series];
    }

    public function test_retira_del_pacs_del_demo_solo_lo_que_no_es_de_la_coleccion(): void
    {
        config(['demo.restablecer.pacs' => ['url' => 'http://orthanc-demo.test', 'user' => 'exclierad-limpieza', 'password' => 'clave-de-prueba', 'nombre' => 'EXCLIERAD-DEMO', 'max_estudios' => 500],
            'services.pacs.user' => 'exclierad-lectura', 'viewer.pacs_write.user' => 'exclierad-visor']);
        $this->fakeOrthanc();
        $this->artisan('demo:restablecer --capturar')->assertSuccessful();
        $m = DemoSnapshot::fromConfig()->manifest();
        $this->assertCount(2, $m['pacs']['studies']);
        $this->assertCount(3, $m['pacs']['instances']);

        $this->orthanc = 'visitantes';
        $this->artisan('demo:restablecer --simular')->assertSuccessful();
        $this->assertSame([], $this->deleted, 'Simular no borra del PACS');
        $this->artisan('demo:restablecer')->assertSuccessful();
        $deleted = $this->deleted;
        sort($deleted);
        $this->assertSame([
            '/instances/cccccccc-99999999-66666666-77777777-88888888',
            '/series/ffffffff-11111111-22222222-33333333-44444444',
            '/studies/dddddddd-11111111-22222222-33333333-44444444',
        ], $deleted);
        // Siempre con el usuario de limpieza.
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Basic '.base64_encode('exclierad-limpieza:clave-de-prueba')));
    }

    public function test_no_borra_nada_si_el_pacs_no_es_el_del_demo_ni_con_el_usuario_de_lectura(): void
    {
        config(['demo.restablecer.pacs' => ['url' => 'http://orthanc-demo.test', 'user' => 'exclierad-limpieza', 'password' => 'clave-de-prueba', 'nombre' => 'EXCLIERAD-DEMO', 'max_estudios' => 500]]);
        $this->fakeOrthanc();
        $p = $this->patient('Sembrada');
        $this->artisan('demo:restablecer --capturar')->assertSuccessful();
        $p->update(['first_name' => 'Cambio']);

        // Otro PACS (casi nada de la colección protegida): se niega antes de tocar la base.
        $this->orthanc = 'otro';
        $this->artisan('demo:restablecer')->assertFailed();
        $this->assertSame([], $this->deleted);
        $this->assertSame('Cambio', $p->fresh()->first_name);

        // Otro PACS que también tiene la colección pública completa (el de pruebas, el de la red de demostración):
        // pasaría el 90 % de lo protegido; lo frena su nombre. Encontrado al probar contra ~/orthanc-pruebas.
        $this->orthanc = 'visitantes';
        $this->orthancName = 'OrthancPruebasVisor';
        $this->artisan('demo:restablecer')->assertFailed();
        $this->assertSame([], $this->deleted);
        $this->assertSame('Cambio', $p->fresh()->first_name);
        $this->orthancName = 'EXCLIERAD-DEMO';
        // Sin nombre configurado, tampoco.
        config(['demo.restablecer.pacs.nombre' => '']);
        $this->artisan('demo:restablecer')->assertFailed();
        config(['demo.restablecer.pacs.nombre' => 'EXCLIERAD-DEMO']);
        // Más estudios por retirar que el tope de una limpieza: no parece el PACS del demo.
        config(['demo.restablecer.pacs.max_estudios' => 0]);
        $this->artisan('demo:restablecer')->assertFailed();
        $this->assertSame([], $this->deleted);
        config(['demo.restablecer.pacs.max_estudios' => 500]);

        // El usuario de limpieza no puede ser el de lectura de la app ni el de escritura del visor.
        $this->orthanc = 'visitantes';
        config(['services.pacs.user' => 'exclierad-limpieza']);
        $this->artisan('demo:restablecer')->assertFailed();
        config(['services.pacs.user' => 'otro', 'viewer.pacs_write.user' => 'exclierad-limpieza']);
        $this->artisan('demo:restablecer')->assertFailed();
        $this->assertSame([], $this->deleted);
    }
}
