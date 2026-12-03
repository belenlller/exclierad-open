<?php

namespace Tests\Feature;

use App\Console\Commands\CargarCie;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\MedicalCatalog;
use App\Models\User;
use Database\Seeders\MedicalCatalogsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ni el CIE-10 ni el CIE-11 vienen en el repositorio (derechos de terceros; el CIE-11 es de la OMS con
 * CC BY-ND 3.0 IGO): la instalación desde cero sigue sin ellos y cada centro carga los suyos con
 * `catalogos:cargar-cie` o deja el CIE-11 en database/data/cie11.csv. Se prueba con un CSV mínimo de códigos
 * ficticios (tests/Fixtures/cie/cie-minimo.csv), nunca con un catálogo.
 */
class CargarCieTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE = 'tests/Fixtures/cie/cie-minimo.csv';

    /** @var list<string> */
    private array $temporales = [];

    /** @var list<string> */
    private array $directorios = [];

    protected function tearDown(): void
    {
        foreach ($this->temporales as $f) {
            @unlink($f);
        }
        foreach ($this->directorios as $d) {
            @rmdir($d.'/data');
            @rmdir($d);
        }
        parent::tearDown();
    }

    private function csv(string $contenido): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'cie').'.csv';
        file_put_contents($ruta, $contenido);
        $this->temporales[] = $ruta;

        return $ruta;
    }

    private function cie10(): array
    {
        return MedicalCatalog::ofType('CIE10')->orderBy('code')->pluck('description', 'code')->all();
    }

    public function test_el_repositorio_no_trae_ni_el_cie10_ni_el_cie11(): void
    {
        $this->assertFileDoesNotExist(database_path('data/cie10.csv'));
        $this->assertFileDoesNotExist(database_path('data/cie11.csv'));
    }

    public function test_carga_el_csv_minimo_salta_encabezado_y_renglones_invalidos_y_es_idempotente(): void
    {
        $this->artisan('catalogos:cargar-cie', ['tipo' => 'cie-10', 'archivo' => base_path(self::FIXTURE)])
            ->expectsOutputToContain('CIE10: 4 nuevos, 0 actualizados, 0 sin cambio; 3 renglones omitidos.')
            ->assertSuccessful();

        $this->assertSame([
            'PRB01' => 'DIAGNOSTICO FICTICIO DE PRUEBA UNO',
            'PRB02' => 'DIAGNOSTICO FICTICIO, CON COMA',
            'PRB03' => 'Diagnóstico ficticio con acento',
            'PRB06' => 'DIAGNOSTICO FICTICIO SEIS',
        ], $this->cie10());
        $this->assertSame(1, AuditLog::where('action', CargarCie::ACTION)->count());

        // Repetirlo no duplica nada.
        $this->artisan('catalogos:cargar-cie', ['tipo' => 'CIE10', 'archivo' => base_path(self::FIXTURE)])
            ->expectsOutputToContain('CIE10: 0 nuevos, 0 actualizados, 4 sin cambio')
            ->assertSuccessful();
        $this->assertCount(4, $this->cie10());
    }

    public function test_actualiza_descripciones_y_reemplazar_conserva_los_diagnosticos_personales(): void
    {
        $medico = User::create(['name' => 'Médico Ficticio', 'email' => 'medico@test.local', 'password' => bcrypt('x'),
            'role' => UserRole::MEDICO->value, 'branch_id' => Branch::create(['name' => 'Sucursal'])->id]);
        MedicalCatalog::create(['code' => 'PRB01', 'description' => 'Personal del médico', 'type' => 'PERSONAL', 'user_id' => $medico->id]);
        $this->artisan('catalogos:cargar-cie', ['tipo' => 'CIE10', 'archivo' => base_path(self::FIXTURE)])->assertSuccessful();

        $otro = $this->csv("PRB01,DESCRIPCION CORREGIDA\nPRB09,DIAGNOSTICO FICTICIO NUEVE\n");
        $this->artisan('catalogos:cargar-cie', ['tipo' => 'CIE10', 'archivo' => $otro])
            ->expectsOutputToContain('CIE10: 1 nuevos, 1 actualizados, 0 sin cambio')->assertSuccessful();
        $this->assertSame('DESCRIPCION CORREGIDA', $this->cie10()['PRB01']);
        $this->assertCount(5, $this->cie10());

        $this->artisan('catalogos:cargar-cie', ['tipo' => 'CIE10', 'archivo' => $otro, '--reemplazar' => true])
            ->expectsOutputToContain('5 borrados antes de cargar')->assertSuccessful();
        $this->assertSame(['PRB01', 'PRB09'], array_keys($this->cie10()));
        $this->assertSame(1, MedicalCatalog::where('type', 'PERSONAL')->where('user_id', $medico->id)->count());
    }

    public function test_un_archivo_sin_renglones_validos_no_borra_nada_aunque_pida_reemplazar(): void
    {
        $this->artisan('catalogos:cargar-cie', ['tipo' => 'CIE10', 'archivo' => base_path(self::FIXTURE)])->assertSuccessful();

        $vacio = $this->csv("codigo,descripcion\n,\nSOLO-CODIGO,\n");
        $this->artisan('catalogos:cargar-cie', ['tipo' => 'CIE10', 'archivo' => $vacio, '--reemplazar' => true])
            ->expectsOutputToContain('no se cambió nada')->assertFailed();
        $this->assertCount(4, $this->cie10());
    }

    public function test_rechaza_tipo_desconocido_y_archivo_ilegible(): void
    {
        $this->artisan('catalogos:cargar-cie', ['tipo' => 'CIE9', 'archivo' => base_path(self::FIXTURE)])
            ->expectsOutputToContain('CIE10 o CIE11')->assertFailed();
        $this->artisan('catalogos:cargar-cie', ['tipo' => 'CIE10', 'archivo' => base_path('tests/Fixtures/cie/no-existe.csv')])
            ->expectsOutputToContain('No se puede leer')->assertFailed();
        $this->assertSame([], $this->cie10());
    }

    public function test_lee_un_csv_exportado_en_windows_1252(): void
    {
        $latin = $this->csv(mb_convert_encoding("PRB07,Diagnóstico ficticio en Windows-1252\n", 'Windows-1252', 'UTF-8'));

        $this->artisan('catalogos:cargar-cie', ['tipo' => 'CIE10', 'archivo' => $latin])->assertSuccessful();
        $this->assertSame('Diagnóstico ficticio en Windows-1252', $this->cie10()['PRB07']);
    }

    /** database/ temporal con lo que se pida en data/: la siembra lo lee ahí y nunca toca database/data real. */
    private function databaseTemporal(array $archivos = []): void
    {
        $dir = sys_get_temp_dir().'/cie-siembra-'.uniqid();
        mkdir($dir.'/data', 0777, true);
        $this->directorios[] = $dir;
        foreach ($archivos as $nombre => $origen) {
            copy($origen, $dir.'/data/'.$nombre);
            $this->temporales[] = $dir.'/data/'.$nombre;
        }
        $this->app->useDatabasePath($dir);
    }

    public function test_el_seeder_sin_catalogos_dice_de_donde_obtenerlos_y_sigue(): void
    {
        $this->databaseTemporal();

        // Una expectativa por aviso: cada renglón de la consola cumple solo una.
        $this->artisan('db:seed', ['--class' => MedicalCatalogsSeeder::class, '--force' => true])
            ->expectsOutputToContain('catalogos:cargar-cie CIE10')
            ->expectsOutputToContain('SimpleTabulation-ICD-11-MMS-es')
            ->assertSuccessful();
        foreach (['https://icd.who.int', 'CC BY-ND 3.0 IGO', 'database/data/cie11.csv', 'catalogos:cargar-cie CIE11'] as $dato) {
            $this->assertStringContainsString($dato, MedicalCatalogsSeeder::MISSING['CIE11']);
        }

        $this->assertSame(0, MedicalCatalog::ofType('CIE10')->count());
        $this->assertSame(0, MedicalCatalog::ofType('CIE11')->count());
    }

    public function test_el_seeder_carga_el_cie11_que_dejo_la_instalacion_y_no_lo_repite(): void
    {
        // El CSV mínimo de códigos ficticios hace las veces del cie11.csv de una instalación.
        $this->databaseTemporal(['cie11.csv' => base_path(self::FIXTURE)]);

        $this->artisan('db:seed', ['--class' => MedicalCatalogsSeeder::class, '--force' => true])
            ->expectsOutputToContain('CIE11 → 4 códigos')
            ->assertSuccessful();
        $this->assertSame(4, MedicalCatalog::ofType('CIE11')->count());
        $this->assertSame(0, MedicalCatalog::ofType('CIE10')->count());

        $this->artisan('db:seed', ['--class' => MedicalCatalogsSeeder::class, '--force' => true])
            ->expectsOutputToContain('CIE11 ya cargado')
            ->assertSuccessful();
        $this->assertSame(4, MedicalCatalog::ofType('CIE11')->count());
    }
}
