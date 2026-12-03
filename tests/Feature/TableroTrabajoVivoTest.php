<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Models\Study;
use App\Models\StudyCost;
use App\Services\DashboardWidgetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * BX-21 (decisión de producto, 2026-10-24): los widgets de pendientes del tablero cuentan solo trabajo vivo. Lo
 * creado antes de la fecha de arranque (config app.fecha_arranque) sigue en las listas, pero no infla
 * «Pendientes de interpretar», «En revisión», «Para entrega», etc. Ficticio.
 */
class TableroTrabajoVivoTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.fecha_arranque' => '2026-10-24']);
        $this->travelTo('2026-10-25 12:00:00');
    }

    /** Un estudio en el estado dado: vivo o anterior al arranque. */
    private function estudio(StudyStatus $status, string $origen = 'vivo'): Study
    {
        $study = $this->studyIn($this->main, $status, '2026-10-20 10:00:00');
        StudyCost::create(['study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'price' => 100]);

        $cambios = match ($origen) {
            'antiguo' => ['created_at' => '2026-09-01 10:00:00'],
            default => [],
        };
        if ($cambios) {
            DB::table('studies')->where('id', $study->id)->update($cambios);
        }

        return $study;
    }

    private function widgets(array $keys): array
    {
        return (new DashboardWidgetService(null, '2026-10-01', '2026-10-31', null))->compute($keys);
    }

    public function test_los_pendientes_no_cuentan_lo_anterior_al_arranque(): void
    {
        foreach (['vivo', 'antiguo'] as $origen) {
            $this->estudio(StudyStatus::EN_PROCESO, $origen);
            $this->estudio(StudyStatus::EN_REVISION, $origen);
            $this->estudio(StudyStatus::APROBADO, $origen);
            $this->estudio(StudyStatus::RETRASO, $origen);
        }

        $data = $this->widgets(['pendientes_interpretar', 'en_revision', 'para_entrega', 'retrasos',
            'por_cobrar', 'lista_pendientes_interpretar', 'lista_para_entrega', 'lista_por_cobrar']);

        // EN_PROCESO y EN_REVISION vivos.
        $this->assertSame(2, $data['pendientes_interpretar']['value']);
        $this->assertSame(1, $data['en_revision']['value']);
        // APROBADO y RETRASO vivos.
        $this->assertSame(2, $data['para_entrega']['value']);
        $this->assertSame(1, $data['retrasos']['value']);
        // Los cuatro vivos, sin cobro, a 100 cada uno.
        $this->assertEquals(400.0, $data['por_cobrar']['value']);
        $this->assertCount(2, $data['lista_pendientes_interpretar']['items']);
        $this->assertCount(2, $data['lista_para_entrega']['items']);
        $this->assertCount(4, $data['lista_por_cobrar']['items']);

        // Lo anterior al arranque sigue ahí para consultarse.
        $this->assertSame(8, Study::count());
    }

    public function test_sin_fecha_de_arranque_todo_cuenta(): void
    {
        config(['app.fecha_arranque' => '']);
        $this->estudio(StudyStatus::EN_PROCESO, 'vivo');
        $this->estudio(StudyStatus::EN_PROCESO, 'antiguo');

        // Sin fecha de arranque, el «antiguo» vuelve a contar.
        $this->assertSame(2, $this->widgets(['pendientes_interpretar'])['pendientes_interpretar']['value']);
    }

    public function test_mis_asignados_tampoco_cuenta_lo_anterior_al_arranque(): void
    {
        $medico = $this->staff(\App\Enums\UserRole::MEDICO, $this->main);
        foreach (['vivo', 'antiguo'] as $origen) {
            $this->estudio(StudyStatus::EN_PROCESO, $origen)->update(['radiologist_id' => $medico->id]);
        }

        $data = (new DashboardWidgetService(null, '2026-10-01', '2026-10-31', $medico->id))->compute(['mis_asignados']);
        $this->assertSame(1, $data['mis_asignados']['value']);
    }

    public function test_bx11_las_listas_no_dejan_espacio_antes_de_la_coma(): void
    {
        $study = $this->estudio(StudyStatus::APROBADO);
        $study->patient->update(['first_name' => 'PACIENTE', 'paternal_last_name' => 'FICTICIO', 'maternal_last_name' => null]);
        $pendiente = $this->estudio(StudyStatus::EN_PROCESO);
        $pendiente->patient->update(['first_name' => 'OTRO', 'paternal_last_name' => 'FICTICIO', 'maternal_last_name' => '']);

        $data = $this->widgets(['estudios_recientes', 'lista_para_entrega', 'lista_pendientes_interpretar', 'lista_por_cobrar']);

        $nombres = collect($data)->flatMap(fn ($w) => array_column($w['items'], 'patient'))->unique()->sort()->values()->all();
        $this->assertSame(['FICTICIO, OTRO', 'FICTICIO, PACIENTE'], $nombres);
    }
}
