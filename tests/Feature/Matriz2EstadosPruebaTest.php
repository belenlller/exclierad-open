<?php

namespace Tests\Feature;

use App\Domain\Workflow\ExamProgress;
use App\Enums\StudyStatus;
use App\Enums\TestState;
use App\Enums\UserRole;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Matriz 2, renglones 44 y 40: estados obligatorios de la prueba (solicitado, citado, admitido, comenzado,
 * finalizado, dictado, aprobado) visibles y filtrables sobre las etapas existentes, sin cambiar los valores
 * internos; y la línea de pasos por usuario en el panel del estudio.
 */
class Matriz2EstadosPruebaTest extends TestCase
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

    /** @return array<string, Study> un estudio en cada estado, construido por las puertas reales del flujo */
    private function oneOfEach(): array
    {
        $progress = app(ExamProgress::class);
        $solicitado = $this->studyIn($this->main);
        $progress->defer($solicitado, 'Sin fecha todavía', $this->recepcion);
        $citado = $this->studyIn($this->main);
        $admitido = $progress->admit($this->studyIn($this->main), $this->recepcion);
        $comenzado = $progress->start($progress->admit($this->studyIn($this->main), $this->recepcion), $this->tecnico);
        $finalizado = $progress->complete($progress->start($progress->admit($this->studyIn($this->main), $this->recepcion), $this->tecnico), $this->tecnico);
        $dictado = $this->studyIn($this->main, StudyStatus::EN_REVISION);
        $aprobado = $this->studyIn($this->main, StudyStatus::APROBADO);
        $entregado = $this->studyIn($this->main, StudyStatus::ENTREGADO);
        $cancelado = $this->studyIn($this->main, StudyStatus::CANCELADO);

        return compact('solicitado', 'citado', 'admitido', 'comenzado', 'finalizado', 'dictado', 'aprobado', 'entregado', 'cancelado');
    }

    public function test_cada_estudio_tiene_su_estado_de_la_prueba_sin_tocar_el_estado_interno(): void
    {
        $s = $this->oneOfEach();
        $expected = [
            'solicitado' => 'solicitado', 'citado' => 'citado', 'admitido' => 'admitido', 'comenzado' => 'comenzado',
            'finalizado' => 'finalizado', 'dictado' => 'dictado', 'aprobado' => 'aprobado', 'entregado' => 'aprobado',
            'cancelado' => 'cancelado',
        ];
        foreach ($expected as $key => $state) {
            $this->assertSame($state, TestState::for($s[$key]->fresh())->value, "estudio {$key}");
        }
        // Los valores internos no cambian: el solicitado sigue AGENDADO y el comenzado EN_PROCESO.
        $this->assertSame(StudyStatus::AGENDADO, $s['solicitado']->fresh()->status);
        $this->assertSame(StudyStatus::EN_PROCESO, $s['comenzado']->fresh()->status);
        // Los siete obligatorios, en orden, con nombre visible.
        $this->assertSame(['Solicitado', 'Citado', 'Admitido', 'Comenzado', 'Finalizado', 'Dictado', 'Aprobado'],
            array_map(fn (TestState $t) => $t->label(), TestState::flow()));
    }

    public function test_la_lista_de_trabajo_muestra_y_filtra_por_estado_de_la_prueba(): void
    {
        $s = $this->oneOfEach();
        $props = null;
        $this->actingAs($this->recepcion)->get(route('worklist'))->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$props) {
                $props = $page->toArray()['props'];
            });
        $rows = collect($props['studies'])->keyBy('id');
        $this->assertSame('comenzado', $rows[$s['comenzado']->id]['test_state']['value']);
        $this->assertSame('Dictado', $rows[$s['dictado']->id]['test_state']['label']);
        $this->assertCount(8, $props['catalogs']['testStates']);
        $this->assertSame(['solicitado', 'citado', 'admitido'], $props['catalogs']['myTestSteps']);

        // El filtro coincide con la lectura de cada estudio (la consulta y TestState::for no se desfasan).
        foreach (TestState::cases() as $state) {
            $ids = [];
            $this->actingAs($this->recepcion)->get(route('worklist', ['test_state' => $state->value]))->assertOk()
                ->assertInertia(function (AssertableInertia $page) use (&$ids) {
                    $ids = collect($page->toArray()['props']['studies'])->pluck('id')->sort()->values()->all();
                });
            $want = collect($s)->filter(fn (Study $st) => TestState::for($st->fresh()) === $state)->pluck('id')->sort()->values()->all();
            $this->assertSame($want, $ids, "filtro {$state->value}");
            $this->assertNotEmpty($ids, "filtro {$state->value} vacío");
        }
    }

    public function test_el_panel_del_estudio_trae_la_linea_de_pasos_de_quien_mira(): void
    {
        $study = app(ExamProgress::class)->admit($this->studyIn($this->main), $this->recepcion);

        $tec = $this->actingAs($this->tecnico)->getJson("/studies/{$study->id}/flujo")->assertOk()->json();
        $this->assertSame('admitido', $tec['test_state']['value']);
        $this->assertSame(['comenzado', 'finalizado'], $tec['my_steps']);
        $this->assertCount(8, $tec['test_states']);

        $medico = $this->staff(UserRole::MEDICO, $this->main);
        $this->assertSame([TestState::DICTADO, TestState::APROBADO], TestState::stepsFor($medico->role));
        $this->assertSame([TestState::DICTADO], TestState::stepsFor(UserRole::RADIOLOGO_RESIDENTE));
        $this->assertCount(7, TestState::stepsFor(UserRole::ADMIN));
    }
}
