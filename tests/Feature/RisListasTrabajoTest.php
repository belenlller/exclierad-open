<?php

namespace Tests\Feature;

use App\Domain\Workflow\ExamProgress;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Modality;
use App\Models\PacsStudy;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use App\Models\UserListPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Cédula 113, 114, 118, 132, 134, 135, 137 y 140: lista de trabajo por técnico, sala, modalidad y etapa;
 * columnas, orden y filtros guardados por usuario; íconos de etapa e imágenes; alerta si las imágenes no
 * corresponden al paciente; banderas.
 */
class RisListasTrabajoTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private User $recepcion;

    private User $tecnico;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $this->tecnico = $this->staff(UserRole::TECNICO, $this->main);
    }

    /** @return list<int> ids de la lista con esos filtros */
    private function ids(User $user, array $filters): array
    {
        $ids = [];
        $this->actingAs($user)->get(route('worklist', $filters))->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$ids) {
                $ids = collect($page->toArray()['props']['studies'])->pluck('id')->sort()->values()->all();
            });

        return $ids;
    }

    public function test_lista_por_tecnico_sala_modalidad_etapa_y_prioridad(): void
    {
        $rm = $this->equipmentIn($this->main, 'RM-1');
        $ct = Modality::firstOrCreate(['code' => 'CT'], ['name' => 'Tomografía']);
        $tac = StudyType::create(['modality_id' => $ct->id, 'name' => 'TAC de prueba', 'active' => true]);

        $mio = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $mio->update(['technician_id' => $this->tecnico->id, 'equipment_id' => $rm->id, 'admitted_at' => now()]);
        $tomografia = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $tomografia->studyTypes()->sync([$tac->id]);
        $tomografia->update(['priority' => 'urgente']);
        $citado = $this->studyIn($this->main);
        app(ExamProgress::class)->start($mio->fresh(), $this->tecnico);

        $this->assertSame([$mio->id], $this->ids($this->tecnico, ['technician_id' => 'me']));
        $this->assertSame([$mio->id], $this->ids($this->recepcion, ['technician_id' => $this->tecnico->id]));
        $this->assertSame([$mio->id], $this->ids($this->recepcion, ['equipment_id' => $rm->id]));
        $this->assertSame([$tomografia->id], $this->ids($this->recepcion, ['modality_id' => $ct->id]));
        $this->assertSame([$mio->id], $this->ids($this->recepcion, ['stage' => 'en_proceso']));
        $this->assertSame([$tomografia->id], $this->ids($this->recepcion, ['stage' => 'admitido']));
        $this->assertSame([$citado->id], $this->ids($this->recepcion, ['stage' => 'citado']));
        $this->assertSame([$tomografia->id], $this->ids($this->recepcion, ['priority' => 'urgente']));
    }

    public function test_cada_fila_trae_etapa_imagenes_y_banderas(): void
    {
        $sin = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $con = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $ajeno = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $this->link($con, 'DE PRUEBA^PACIENTE');
        $this->link($ajeno, 'LOPEZ^JUAN');

        $rows = [];
        $this->actingAs($this->recepcion)->get(route('worklist'))->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$rows) {
                $rows = collect($page->toArray()['props']['studies'])->keyBy('id');
            });

        $this->assertSame('admitido', $rows[$sin->id]['stage']['value']);
        $this->assertSame('UserCheck', $rows[$sin->id]['stage']['icon']);
        $this->assertSame('none', $rows[$sin->id]['images_state']['state']);
        $this->assertSame('received', $rows[$con->id]['images_state']['state']);
        $this->assertSame('mismatch', $rows[$ajeno->id]['images_state']['state']);
        $this->assertSame(['LOPEZ JUAN'], $rows[$ajeno->id]['images_state']['dicom_names']);
        $this->assertContains('imagenes', array_column($rows[$ajeno->id]['flags'], 'code'));
    }

    public function test_alerta_al_abrir_imagenes_que_no_corresponden(): void
    {
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $this->link($study, 'LOPEZ^JUAN');
        $this->actingAs($this->recepcion)->getJson(route('studies.flow', $study))->assertOk()
            ->assertJsonPath('images.state', 'mismatch')
            ->assertJsonPath('images.label', 'Las imágenes no corresponden al paciente');

        $bien = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $this->link($bien, 'DE PRUEBA^PACIENTE');
        $this->actingAs($this->recepcion)->getJson(route('studies.flow', $bien))->assertJsonPath('images.state', 'received');
    }

    public function test_columnas_orden_y_filtros_guardados_por_usuario(): void
    {
        $this->actingAs($this->tecnico)->putJson(route('lists.columns', 'worklist'), ['columns' => [
            ['key' => 'paciente', 'visible' => true], ['key' => 'etapa', 'visible' => true],
            ['key' => 'imagenes', 'visible' => true], ['key' => 'convenio', 'visible' => false],
        ]])->assertOk()->assertJsonPath('columns.1.key', 'etapa');

        $this->actingAs($this->tecnico)->postJson(route('lists.filters.save', 'worklist'), [
            'name' => 'Mi sala de RM', 'filters' => ['technician_id' => 'me', 'stage' => 'admitido', 'range' => 'hoy', 'otra' => 'x'],
        ])->assertOk()->assertJsonPath('saved_filters.0.filters', ['technician_id' => 'me', 'stage' => 'admitido', 'range' => 'hoy']);

        $this->actingAs($this->tecnico)->get(route('worklist'))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('listPrefs.columns.0.key', 'paciente')->where('listPrefs.saved_filters.0.name', 'Mi sala de RM'));
        // Lo de uno no le cambia la lista a otro.
        $this->actingAs($this->recepcion)->get(route('worklist'))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('listPrefs.columns', null)->where('listPrefs.saved_filters', []));

        $this->actingAs($this->tecnico)->deleteJson(route('lists.filters.delete', 'worklist'), ['name' => 'Mi sala de RM'])
            ->assertOk()->assertJsonPath('saved_filters', []);
        $this->actingAs($this->tecnico)->putJson(route('lists.columns', 'worklist'), ['columns' => null])->assertJsonPath('columns', null);
        $this->actingAs($this->tecnico)->putJson(route('lists.columns', 'otra'), ['columns' => null])->assertNotFound();
        $this->assertSame(1, UserListPreference::count());
        $this->post('/logout');
        auth()->logout();
        $this->putJson(route('lists.columns', 'worklist'), ['columns' => null])->assertUnauthorized();
    }

    public function test_bandeja_del_radiologo_personalizable_cedula_114(): void
    {
        $medico = $this->staff(UserRole::MEDICO, $this->main);
        $otro = $this->staff(UserRole::MEDICO, $this->main);

        // Datos de cada tarjeta y su orden, solo de este radiólogo.
        $this->actingAs($medico)->putJson(route('lists.columns', 'interpretaciones'), ['columns' => [
            ['key' => 'fecha', 'visible' => true], ['key' => 'servicios', 'visible' => true], ['key' => 'folio', 'visible' => false],
        ]])->assertOk()->assertJsonPath('columns.0.key', 'fecha');

        // Filtros guardados con médico y fechas fijas (la bandeja sí las guarda); lo que no es filtro se descarta.
        $this->actingAs($medico)->postJson(route('lists.filters.save', 'interpretaciones'), [
            'name' => 'Sin asignar de octubre',
            'filters' => ['medico_id' => 'sin-asignar', 'start_date' => '2026-10-01', 'end_date' => '2026-10-31', 'status' => '1', 'otra' => 'x'],
        ])->assertOk()->assertJsonPath('saved_filters.0.filters', [
            'medico_id' => 'sin-asignar', 'start_date' => '2026-10-01', 'end_date' => '2026-10-31', 'status' => '1',
        ]);
        $this->actingAs($medico)->postJson(route('lists.filters.save', 'interpretaciones'), [
            'name' => 'Mis de hoy', 'filters' => ['medico_id' => (string) $medico->id, 'range' => 'hoy'],
        ])->assertOk()->assertJsonPath('saved_filters.1.filters', ['medico_id' => (string) $medico->id, 'range' => 'hoy']);

        // Valores fuera de forma se rechazan.
        $this->actingAs($medico)->postJson(route('lists.filters.save', 'interpretaciones'), [
            'name' => 'Mala', 'filters' => ['medico_id' => '1 OR 1=1'],
        ])->assertUnprocessable();
        $this->actingAs($medico)->postJson(route('lists.filters.save', 'interpretaciones'), [
            'name' => 'Mala', 'filters' => ['start_date' => '31/10/2026'],
        ])->assertUnprocessable();

        // La bandeja entrega las preferencias de quien la abre, no las de otro.
        $this->actingAs($medico)->get(route('interpretations.index'))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('listPrefs.columns.0.key', 'fecha')->where('listPrefs.saved_filters.0.name', 'Sin asignar de octubre'));
        $this->actingAs($otro)->get(route('interpretations.index'))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('listPrefs.columns', null)->where('listPrefs.saved_filters', []));
        // Las preferencias de la bandeja no tocan las de la lista de trabajo.
        $this->assertSame(['interpretaciones'], UserListPreference::where('user_id', $medico->id)->pluck('list_key')->all());
    }

    private function link(Study $study, string $dicomName): void
    {
        $pacs = PacsStudy::create([
            'orthanc_id' => uniqid('o'), 'study_instance_uid' => '1.2.3.'.random_int(1000, 999999),
            'dicom_patient_name' => $dicomName, 'state' => 'linked', 'series_count' => 1, 'instances_count' => 10,
        ]);
        $study->pacsStudies()->attach($pacs->id, ['matched_by' => 'manual', 'status' => 'confirmed']);
    }
}
