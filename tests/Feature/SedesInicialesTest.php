<?php

namespace Tests\Feature;

use App\Console\Commands\SedesIniciales;
use App\Domain\Pacs\DicomStudyData;
use App\Domain\Pacs\PacsSite;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Equipment;
use App\Models\Modality;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `rad:sedes-iniciales` con el ejemplo ficticio del paquete de marca (database/data/sedes-iniciales.ejemplo.php)
 * sobre una base vacía que imita una instalación: la Matriz, una sede histórica que ya existe y las
 * modalidades. Todo o nada, idempotente y con
 * --dry-run que no escribe. El archivo llega por BRAND_PACKAGE_DIR (como en una instancia real) o por --archivo.
 */
class SedesInicialesTest extends TestCase
{
    use RefreshDatabase;

    private Branch $matriz;

    private Branch $historic;

    protected function setUp(): void
    {
        parent::setUp();
        $this->matriz = Branch::create(['name' => 'Matriz', 'code' => 'MAT', 'is_main' => true]);
        $this->historic = Branch::create(['name' => 'Sede histórica']); // ya existe: activa, sin clave
        // Paquete de marca de prueba: carpeta temporal con el ejemplo ficticio como sedes-iniciales.php.
        $dir = sys_get_temp_dir().'/paquete-sedes-'.getmypid();
        @mkdir($dir, 0700, true);
        copy(database_path('data/sedes-iniciales.ejemplo.php'), "{$dir}/sedes-iniciales.php");
        config(['brand.package_dir' => $dir]);
        foreach (['TC', 'TC', 'US', 'RX', 'RM', 'RM', 'MG', 'DO'] as $code) {
            Modality::create(['code' => $code, 'name' => "Modalidad {$code}"]);
        }
    }

    private function snapshot(): array
    {
        return [
            Branch::orderBy('id')->get()->map->only(['id', 'code', 'name', 'active', 'modules', 'pacs_codes', 'logo_path'])->all(),
            Equipment::orderBy('id')->get()->map->only(['id', 'branch_id', 'name', 'station_name', 'model', 'serial_number', 'active'])->all(),
            AuditLog::count(),
        ];
    }

    public function test_el_dry_run_muestra_el_plan_y_no_escribe(): void
    {
        $before = $this->snapshot();

        $this->artisan('rad:sedes-iniciales', ['--dry-run' => true])
            ->expectsOutputToContain('+ Unidad nueva: Norte')
            ->expectsOutputToContain('pacs_codes: (vacío) → DMO')
            ->expectsOutputToContain('+ Equipo nuevo: Norte · RM Demo Norte 1.5T')
            ->expectsOutputToContain('Simulación (--dry-run): no se escribió nada.')
            ->assertSuccessful();

        $this->assertSame($before, $this->snapshot());
    }

    public function test_aplica_todo_y_la_segunda_vez_no_cambia_nada(): void
    {
        $this->artisan('rad:sedes-iniciales')->expectsOutputToContain('Aplicado:')->assertSuccessful();

        $norte = Branch::where('code', 'NTE')->sole();
        $this->assertSame('Sucursal Norte', $norte->name);
        $this->assertSame('(614) 000 00 00', $norte->phone);
        $this->assertSame(['agenda', 'interpretacion', 'portal', 'worklist'], collect($norte->modules)->sort()->values()->all());
        $this->assertSame('DNT', $norte->pacs_codes);
        $this->assertSame('brands/demo/norte/logo.png', $norte->logo_path);
        $this->assertTrue($norte->active);
        $this->assertNull($norte->sanitary_license, 'los datos sanitarios se capturan en Catálogos');
        $this->assertSame(0, $norte->hours()->count());

        $this->assertSame('DMO', $this->matriz->fresh()->pacs_codes);
        $historic = $this->historic->fresh();
        $this->assertSame(['HIS', false, ['interpretacion'], 'DHS'], [$historic->code, $historic->active, $historic->modules, $historic->pacs_codes]);

        $this->assertSame(8, Equipment::where('branch_id', $this->matriz->id)->count());
        $this->assertSame(1, Equipment::where('branch_id', $norte->id)->count());
        $this->assertSame(1, Equipment::where('branch_id', $historic->id)->count());
        $this->assertSame('NORTEMRI', Equipment::where('branch_id', $norte->id)->sole()->ae_title);
        $this->assertFalse(Equipment::where('station_name', 'DEMO-CT-00')->sole()->active, 'la TC anterior queda inactiva');
        $this->assertSame(13, AuditLog::where('action', SedesIniciales::ACTION)->count(), '3 unidades y 10 equipos');

        $before = $this->snapshot();
        $this->artisan('rad:sedes-iniciales')->expectsOutputToContain('Sin cambios')->assertSuccessful();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_el_ligado_reconoce_los_equipos_y_codigos_sembrados(): void
    {
        $this->artisan('rad:sedes-iniciales')->assertSuccessful();
        $norte = Branch::where('code', 'NTE')->sole();

        $site = fn (array $mod, ?string $man, ?string $model, ?string $station, ?string $serial = null, ?string $acc = null) => PacsSite::classify(new DicomStudyData(
            orthancId: 'x', studyInstanceUid: '1.2', patientId: null, patientName: null, birthDate: null, studyDate: '2025-01-10',
            modalities: $mod, description: null, seriesDescriptions: [], accessionNumber: $acc, seriesCount: 1, instancesCount: 1,
            manufacturer: $man, model: $model, stationName: $station, deviceSerial: $serial,
        ));

        $this->assertSame($norte->id, $site(['MR'], 'Fabricante Demo', 'Resonador N15', 'DEMO-RM-NTE', '9001')->branchId);
        $this->assertSame($this->matriz->id, $site(['MR'], 'Fabricante Demo', 'Resonador D15', 'DEMO-RM-01', '1001')->branchId);
        $this->assertSame($this->matriz->id, $site(['DX'], 'Fabricante Demo', 'Radiógrafo DR', 'DEMO-DR-01', '3001')->branchId);
        $this->assertSame($this->matriz->id, $site(['PX'], 'Fabricante Demo', 'Panorámico DP', 'DEMO-PX-01', '4001')->branchId);
        $this->assertSame($this->historic->id, $site(['CT'], 'Fabricante Demo', 'Tomógrafo H64', 'DEMO-CT-HIS')->branchId);
        $this->assertSame($this->historic->id, $site(['CT'], null, null, null, null, 'DHS-00001-1')->branchId);
        $this->assertFalse($site(['CT'], 'Otra Marca', 'Z', 'HOSPITAL-1')->autoLink, 'CD externo → revisión');
    }

    public function test_todo_o_nada_sin_la_sede_historica(): void
    {
        $this->historic->delete();
        $before = $this->snapshot();

        $this->artisan('rad:sedes-iniciales')->expectsOutputToContain('No se aplicó nada')->assertFailed();
        $this->assertSame($before, $this->snapshot());

        $this->artisan('rad:sedes-iniciales', ['--omitir' => 'historica'])->assertSuccessful();
        $this->assertSame('DMO', $this->matriz->fresh()->pacs_codes);
        $this->assertSame(1, Branch::where('code', 'NTE')->count());
    }

    public function test_no_pisa_lo_capturado_distinto_salvo_con_forzar(): void
    {
        $this->matriz->update(['pacs_codes' => 'XYZ']);
        $before = $this->snapshot();

        $this->artisan('rad:sedes-iniciales')->expectsOutputToContain('«pacs_codes» ya vale «XYZ»')->assertFailed();
        $this->assertSame($before, $this->snapshot());

        $this->artisan('rad:sedes-iniciales', ['--forzar' => true])->assertSuccessful();
        $this->assertSame('DMO', $this->matriz->fresh()->pacs_codes);
    }

    public function test_sin_una_modalidad_no_aplica_nada(): void
    {
        Modality::where('code', 'MG')->delete();
        $before = $this->snapshot();

        $this->artisan('rad:sedes-iniciales')->expectsOutputToContain('No existe la modalidad MG')->assertFailed();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_sin_paquete_ni_archivo_falla_claro(): void
    {
        config(['brand.package_dir' => '']);

        $this->artisan('rad:sedes-iniciales')->expectsOutputToContain('Sin archivo de sedes')->assertFailed();
        $this->artisan('rad:sedes-iniciales', ['--archivo' => database_path('data/sedes-iniciales.ejemplo.php'), '--dry-run' => true])->assertSuccessful();
    }

    public function test_omitir_solo_acepta_secciones_del_archivo(): void
    {
        $this->artisan('rad:sedes-iniciales', ['--omitir' => 'matriz'])->assertFailed();
        $this->artisan('rad:sedes-iniciales', ['--omitir' => 'no-existe'])->assertFailed();
    }
}
