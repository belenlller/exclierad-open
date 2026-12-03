<?php

namespace Tests\Feature;

use App\Domain\Pacs\PacsSite;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Equipment;
use App\Models\PacsStudy;
use App\Models\Setting;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\FakesOrthanc;
use Tests\TestCase;

/**
 * Sede de cada estudio del PACS (D-16, diseño de sucursales): por el código del
 * AccessionNumber y, sin código, por el equipo que lo hizo (modalidad + fabricante + modelo + AE o
 * estación, y serie si viene). Con sede, un estudio solo se liga contra los de su unidad; un código que no
 * es de ninguna unidad o un equipo desconocido (CD externos) van a revisión. Sin códigos capturados, el
 * ligado sigue como antes. Datos y equipos 100 % ficticios.
 */
class PacsSiteTest extends TestCase
{
    use BuildsPortalFixtures;
    use FakesOrthanc;
    use RefreshDatabase;

    private Branch $norte;

    private StudyType $rm;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::flushCache();
        $this->setUpPortalFixtures();
        $this->setUpOrthanc();
        $this->rm = $this->studyTypeFor('MR', 'Resonancia magnética de cráneo');
        // PA-15: «Ligado PACS» está apagado por omisión salvo para el Admin; aquí se enciende por plantilla
        // de rol para probar la bandeja con el personal que la usaría.
        foreach ([\App\Enums\UserRole::ADMINISTRATIVO, \App\Enums\UserRole::RECEPCION, \App\Enums\UserRole::TECNICO, \App\Enums\UserRole::MEDICO] as $role) {
            \App\Models\RoleViewSetting::create(['role' => $role->value, 'view_key' => 'menu.pacs', 'capability' => 'ver', 'enabled' => true]);
        }
        $this->branch->update(['is_main' => true]);
        $this->norte = Branch::create(['name' => 'Segunda sede de prueba']);
    }

    private function codes(): void
    {
        $this->branch->update(['pacs_codes' => 'AAA']);
        $this->norte->update(['pacs_codes' => 'BBB']);
    }

    private function dicom(string $uid, int $patientId, string $date, string $accession = '', array $device = []): void
    {
        $this->orthancStudy(['uid' => $uid, 'patient_id' => (string) $patientId, 'name' => 'GOMEZ^ANA',
            'dob' => '19800315', 'date' => str_replace('-', '', $date), 'modalities' => ['MR'], 'accession' => $accession] + $device);
    }

    /** Equipo del catálogo con su identidad DICOM (ficticia). */
    private function equipo(Branch $branch, string $model, string $station, ?string $serial = null): Equipment
    {
        return Equipment::create([
            'branch_id' => $branch->id, 'modality_id' => $this->rm->modality_id, 'name' => $model.' '.$station,
            'manufacturer' => 'Fabricante Demo', 'model' => $model, 'station_name' => $station, 'serial_number' => $serial,
            'capacity' => 1, 'active' => false,
        ]);
    }

    private const DEMO_RM = ['manufacturer' => 'Fabricante Demo Medical', 'model' => 'Resonador X', 'station' => 'ESTACION-A', 'serial' => '111'];

    private function link(): void
    {
        $this->artisan('rad:pacs-ligar')->assertSuccessful();
    }

    private function ana()
    {
        return $this->patient(['first_name' => 'Ana', 'paternal_last_name' => 'Gómez', 'birth_date' => '1980-03-15']);
    }

    public function test_lee_el_codigo_de_sede_del_accession(): void
    {
        $this->assertSame('AAA', PacsSite::code('aaa-01234-5'));
        $this->assertSame('BBB', PacsSite::code('BBB-9-1'));
        $this->assertNull(PacsSite::code('123456'));
        $this->assertNull(PacsSite::code(''));
        $this->assertNull(PacsSite::code(null));
    }

    public function test_sin_codigos_capturados_liga_como_antes(): void
    {
        $patient = $this->ana();
        $study = $this->appStudy($patient, '2026-03-02', [$this->rm], ['branch_id' => $this->norte->id]);
        $this->dicom('1.2.3.1', $patient->id, '2026-03-02', 'AAA-00001-1');

        $this->link();

        $pacs = PacsStudy::sole();
        $this->assertSame(PacsStudy::LINKED, $pacs->state);
        $this->assertSame([$study->id], $pacs->studies->pluck('id')->all());
        $this->assertNull($pacs->branch_id);
        $this->assertSame('AAA', $pacs->site_code);
    }

    public function test_con_codigo_de_una_unidad_solo_liga_contra_esa_unidad(): void
    {
        $this->codes();
        $patient = $this->ana();
        // El mismo paciente (expediente compartido) tiene RM el mismo día en las dos sedes.
        $matriz = $this->appStudy($patient, '2026-03-02', [$this->rm]);
        $norte = $this->appStudy($patient, '2026-03-02', [$this->rm], ['branch_id' => $this->norte->id]);
        $this->dicom('1.2.3.2', $patient->id, '2026-03-02', 'BBB-00002-2');
        $this->dicom('1.2.3.3', $patient->id, '2026-03-02', 'AAA-00003-3');

        $this->link();

        $deNorte = PacsStudy::where('study_instance_uid', '1.2.3.2')->sole();
        $this->assertSame(PacsStudy::LINKED, $deNorte->state);
        $this->assertSame([$norte->id], $deNorte->studies->pluck('id')->all());
        $this->assertSame($this->norte->id, $deNorte->branch_id);

        $deMatriz = PacsStudy::where('study_instance_uid', '1.2.3.3')->sole();
        $this->assertSame([$matriz->id], $deMatriz->studies->pluck('id')->all());
        $this->assertSame($this->branch->id, $deMatriz->branch_id);
    }

    public function test_con_codigo_de_una_unidad_no_cae_en_un_estudio_de_la_otra(): void
    {
        $this->codes();
        $patient = $this->ana();
        $this->appStudy($patient, '2026-03-02', [$this->rm], ['branch_id' => $this->norte->id]);
        $this->dicom('1.2.3.4', $patient->id, '2026-03-02', 'AAA-00004-4');

        $this->link();

        $pacs = PacsStudy::sole();
        $this->assertNotSame(PacsStudy::LINKED, $pacs->state);
        $this->assertSame(0, $pacs->studies()->count());
        $this->assertSame($this->branch->id, $pacs->branch_id);
    }

    public function test_un_codigo_que_no_es_de_ninguna_unidad_va_a_revision(): void
    {
        $this->codes();
        $patient = $this->ana();
        $study = $this->appStudy($patient, '2026-03-02', [$this->rm]);
        $this->dicom('1.2.3.5', $patient->id, '2026-03-02', 'CCC-00005-5');

        $this->link();

        $pacs = PacsStudy::sole();
        $this->assertSame(PacsStudy::REVIEW, $pacs->state);
        $this->assertSame([$study->id], $pacs->candidate_study_ids);
        $this->assertSame(0, $pacs->studies()->count());
        $this->assertNull($pacs->branch_id);
        $this->assertSame('CCC', $pacs->site_code);
        $this->assertStringContainsString('CCC', (string) $pacs->match_note);
    }

    public function test_sin_codigo_decide_el_equipo_de_cada_unidad(): void
    {
        $this->codes();
        $deMatriz = $this->equipo($this->branch, 'Resonador X', 'ESTACION-A', '111');
        $deNorte = $this->equipo($this->norte, 'Resonador Y', 'ESTACION-B');
        $patient = $this->ana();
        $matriz = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $norte = $this->appStudy($patient, '2024-09-02', [$this->rm], ['branch_id' => $this->norte->id]);
        $this->dicom('1.2.3.6', $patient->id, '2023-05-10', '', self::DEMO_RM);
        $this->dicom('1.2.3.7', $patient->id, '2024-09-02', '123456', ['manufacturer' => 'FABRICANTE DEMO', 'model' => 'Resonador Y', 'station' => 'estacion-b']);

        $this->link();

        $a = PacsStudy::where('study_instance_uid', '1.2.3.6')->sole();
        $this->assertSame(PacsStudy::LINKED, $a->state);
        $this->assertSame([$matriz->id], $a->studies->pluck('id')->all());
        $this->assertSame([$this->branch->id, $deMatriz->id], [$a->branch_id, $a->equipment_id]);
        $this->assertSame(['Resonador X', 'ESTACION-A', '111'], [$a->device_model, $a->station_name, $a->device_serial]);

        $b = PacsStudy::where('study_instance_uid', '1.2.3.7')->sole();
        $this->assertSame(PacsStudy::LINKED, $b->state);
        $this->assertSame([$norte->id], $b->studies->pluck('id')->all());
        $this->assertSame([$this->norte->id, $deNorte->id], [$b->branch_id, $b->equipment_id]);
    }

    public function test_la_serie_con_ceros_a_la_izquierda_y_las_series_de_un_visor_reconocen_al_equipo(): void
    {
        $this->codes();
        $deMatriz = $this->equipo($this->branch, 'Resonador X', 'ESTACION-A', '111');
        $patient = $this->ana();
        $study = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        // El equipo manda la serie como «00111»; y una serie derivada de Horos firma «Horos» como modelo.
        $this->dicom('1.2.3.20', $patient->id, '2023-05-10', '', ['serial' => '00111'] + self::DEMO_RM);
        $this->dicom('1.2.3.21', $patient->id, '2023-05-10', '', ['model' => 'Horos', 'serial' => '00111'] + self::DEMO_RM);

        $this->link();

        foreach (['1.2.3.20', '1.2.3.21'] as $uid) {
            $p = PacsStudy::where('study_instance_uid', $uid)->sole();
            $this->assertSame(PacsStudy::LINKED, $p->state, $uid);
            $this->assertSame([$this->branch->id, $deMatriz->id], [$p->branch_id, $p->equipment_id], $uid);
            $this->assertSame([$study->id], $p->studies->pluck('id')->all(), $uid);
        }
    }

    public function test_un_visor_no_basta_si_la_estacion_o_la_serie_son_de_otro_equipo(): void
    {
        $this->codes();
        $this->equipo($this->branch, 'Resonador X', 'ESTACION-A', '111');
        $patient = $this->ana();
        $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $this->dicom('1.2.3.22', $patient->id, '2023-05-10', '', ['model' => 'Horos', 'station' => 'OTRA-ESTACION'] + self::DEMO_RM);
        $this->dicom('1.2.3.23', $patient->id, '2023-05-10', '', ['model' => 'Horos', 'serial' => '222'] + self::DEMO_RM);

        $this->link();

        foreach (['1.2.3.22', '1.2.3.23'] as $uid) {
            $this->assertSame(PacsStudy::REVIEW, PacsStudy::where('study_instance_uid', $uid)->sole()->state, $uid);
        }
    }

    public function test_sin_codigo_un_equipo_desconocido_va_a_revision(): void
    {
        $this->codes();
        $this->equipo($this->branch, 'Resonador X', 'ESTACION-A', '111');
        $patient = $this->ana();
        $study = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        // CD de otra institución: otro equipo; y el mismo modelo con otra serie tampoco es el nuestro.
        $this->dicom('1.2.3.8', $patient->id, '2023-05-10', '', ['manufacturer' => 'Otra Marca', 'model' => 'Z', 'station' => 'HOSPITAL-1']);
        $this->dicom('1.2.3.9', $patient->id, '2023-05-10', '', ['serial' => '999'] + self::DEMO_RM);
        $this->dicom('1.2.3.10', $patient->id, '2023-05-10');

        $this->link();

        foreach (['1.2.3.8', '1.2.3.9', '1.2.3.10'] as $uid) {
            $p = PacsStudy::where('study_instance_uid', $uid)->sole();
            $this->assertSame(PacsStudy::REVIEW, $p->state, $uid);
            $this->assertSame([$study->id], $p->candidate_study_ids, $uid);
            $this->assertNull($p->branch_id, $uid);
            $this->assertStringContainsString('equipo desconocido', (string) $p->match_note, $uid);
        }
    }

    public function test_un_equipo_capturado_en_dos_unidades_va_a_revision(): void
    {
        $this->codes();
        $this->equipo($this->branch, 'Resonador X', 'ESTACION-A');
        $this->equipo($this->norte, 'Resonador X', 'ESTACION-A');
        $patient = $this->ana();
        $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $this->dicom('1.2.3.11', $patient->id, '2023-05-10', '', self::DEMO_RM);

        $this->link();

        $this->assertSame(PacsStudy::REVIEW, PacsStudy::sole()->state);
        $this->assertStringContainsString('dos unidades', (string) PacsStudy::sole()->match_note);
    }

    public function test_el_respaldo_por_fecha_esta_apagado_y_al_encenderlo_manda_a_la_principal(): void
    {
        $this->codes();
        $patient = $this->ana();
        $study = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $this->dicom('1.2.3.12', $patient->id, '2023-05-10');

        $this->link();
        $this->assertSame(PacsStudy::REVIEW, PacsStudy::sole()->state);

        config(['sedes.pacs_sin_codigo_hasta' => '2024-07-31']);
        $this->artisan('rad:pacs-ligar', ['--todo' => true])->assertSuccessful();
        $this->assertSame(PacsStudy::LINKED, PacsStudy::sole()->state);
        $this->assertSame([$study->id], PacsStudy::sole()->studies->pluck('id')->all());
    }

    public function test_la_bandeja_de_cada_sede_y_las_decisiones_respetan_la_unidad(): void
    {
        $this->codes();
        $patient = $this->ana();
        $matriz = $this->appStudy($patient, '2026-03-02', [$this->rm]);
        $norte = $this->appStudy($patient, '2026-03-02', [$this->rm], ['branch_id' => $this->norte->id]);
        $this->dicom('1.2.3.8', $patient->id, '2026-03-02', 'CCC-00008-8'); // sin sede segura → revisión
        $this->link();
        $sinSede = PacsStudy::sole();

        $recepcionNorte = $this->staffIn(UserRole::RECEPCION, $this->norte);
        $recepcionMatriz = $this->staffIn(UserRole::RECEPCION, $this->branch);

        $ids = fn (User $u) => collect($this->actingAs($u)->get('/imagenes/revision')->assertOk()
            ->viewData('page')['props']['items'])->pluck('id')->all();
        $this->assertSame([], $ids($recepcionNorte), 'lo que no tiene sede segura no es de la segunda sede');
        $this->assertSame([$sinSede->id], $ids($recepcionMatriz), 'la principal revisa lo que no tiene sede');

        // La segunda sede no decide sobre lo que no ve; la principal no liga a un folio de la otra.
        $this->actingAs($recepcionNorte)->post(route('imagenes.revision.confirmar', $sinSede), ['study_ids' => [$norte->id]])->assertNotFound();
        $this->actingAs($recepcionMatriz)->post(route('imagenes.revision.confirmar', $sinSede), ['study_ids' => [$norte->id]])->assertForbidden();

        // Al confirmar, la sede del estudio DICOM es la del folio.
        $this->actingAs($recepcionMatriz)->post(route('imagenes.revision.confirmar', $sinSede), ['study_ids' => [$matriz->id]])->assertRedirect();
        $this->assertSame($this->branch->id, $sinSede->fresh()->branch_id);
        $this->assertSame(PacsStudy::LINKED, $sinSede->fresh()->state);
    }

    public function test_los_codigos_de_sede_se_capturan_en_catalogos_sin_repetirse(): void
    {
        $admin = $this->staffIn(UserRole::ADMIN, $this->branch);
        $this->norte->update(['pacs_codes' => 'BBB']);

        $this->actingAs($admin)->post(route('catalogs.branches.store'), ['id' => $this->branch->id, 'name' => $this->branch->name, 'pacs_codes' => ' aaa , zz ,AAA'])
            ->assertSessionHasNoErrors();
        $this->assertSame('AAA, ZZ', $this->branch->fresh()->pacs_codes);

        $this->actingAs($admin)->post(route('catalogs.branches.store'), ['id' => $this->branch->id, 'name' => $this->branch->name, 'pacs_codes' => 'AAA, BBB'])
            ->assertSessionHasErrors('pacs_codes');
        $this->actingAs($admin)->post(route('catalogs.branches.store'), ['id' => $this->branch->id, 'name' => $this->branch->name, 'pacs_codes' => 'A1-2'])
            ->assertSessionHasErrors('pacs_codes');
    }

    public function test_la_identidad_del_equipo_se_captura_en_dicom_worklist(): void
    {
        $admin = $this->staffIn(UserRole::ADMIN, $this->branch);
        $equipo = $this->equipo($this->norte, 'Resonador Y', 'VIEJA');

        $this->actingAs($admin)->put("/dicom/equipment/{$equipo->id}", [
            'manufacturer' => 'Fabricante Demo', 'model' => 'Resonador Y', 'ae_title' => 'AE_DEMO',
            'station_name' => 'ESTACION-B', 'serial_number' => '222', 'modality_id' => $this->rm->modality_id,
            'dicom_enabled' => true, 'mwl_enabled' => false,
        ])->assertSessionHasNoErrors();

        $this->assertSame(['ESTACION-B', '222', 'AE_DEMO'], [$equipo->fresh()->station_name, $equipo->fresh()->serial_number, $equipo->fresh()->ae_title]);
    }

    private function staffIn(UserRole $role, Branch $branch): User
    {
        return User::create([
            'name' => 'Usuario '.$role->name, 'email' => strtolower($role->name).'.'.Str::random(6).'@test.local',
            'password' => bcrypt('secret'), 'role' => $role->value, 'branch_id' => $branch->id,
        ]);
    }
}
