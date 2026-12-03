<?php

namespace Tests\Feature;

use App\Domain\Matriz2\ProductivityIndex;
use App\Domain\Workflow\ExamProgress;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Services\DashboardWidgetService;
use App\Support\DashboardWidgets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Matriz 2, renglón 46: índice de productividad gráfico del usuario (citados, registrados, iniciados y demás),
 * configurable por persona y con valores de inicio según el tipo de usuario.
 */
class Matriz2ProductividadTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    public function test_indice_por_tipo_de_usuario_y_configurable(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);
        $progress = app(ExamProgress::class);
        $this->studyIn($this->main);
        $this->studyIn($this->main);
        $admitido = $progress->admit($this->studyIn($this->main), $recepcion);
        $mio = $progress->admit($this->studyIn($this->main), $recepcion);
        $mio->update(['technician_id' => $tecnico->id]);
        $progress->start($mio->fresh(), $tecnico);
        $this->studyIn($this->main, StudyStatus::CANCELADO);
        $this->studyIn($this->other);

        // Recepción: su unidad, citados, admitidos e iniciados.
        $r = ProductivityIndex::compute($recepcion, $this->main->id);
        $this->assertSame(['Citado' => 2, 'Admitido' => 1, 'Comenzado' => 1], collect($r['serie'])->pluck('count', 'name')->all());
        // Técnico: lo suyo.
        $t = ProductivityIndex::compute($tecnico, $this->main->id);
        $this->assertSame('mine', $t['config']['scope']);
        $this->assertSame(['Citado' => 0, 'Admitido' => 0, 'Comenzado' => 1, 'Finalizado' => 0], collect($t['serie'])->pluck('count', 'name')->all());

        // La persona lo configura y se guarda en el servidor.
        $res = $this->actingAs($tecnico)->putJson('/inicio/productividad', ['states' => ['citado', 'comenzado'], 'scope' => 'unit'])->assertOk()->json();
        $this->assertSame(['Citado' => 2, 'Comenzado' => 1], collect($res['serie'])->pluck('count', 'name')->all());
        $this->assertSame(['states' => ['citado', 'comenzado'], 'scope' => 'unit'], ProductivityIndex::configFor($tecnico));
        $this->actingAs($tecnico)->putJson('/inicio/productividad', ['states' => ['otro'], 'scope' => 'unit'])->assertStatus(422);

        // Es un widget del inicio, ofrecido por omisión a recepción, técnicos y médicos.
        $widget = collect(DashboardWidgets::all())->firstWhere('key', 'indice_productividad');
        $this->assertNotNull($widget);
        $this->assertContains(UserRole::TECNICO->value, $widget['roles']);
        $data = (new DashboardWidgetService($this->main->id, now()->toDateString(), now()->toDateString(), $recepcion->id))->compute(['indice_productividad']);
        $this->assertSame(2, $data['indice_productividad']['serie'][0]['count']);
    }
}
