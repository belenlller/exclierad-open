<?php

namespace Tests\Feature\Matriz2;

use App\Domain\Informes\FormSchema;
use App\Domain\Informes\ReportBuilder;
use App\Enums\UserRole;
use App\Models\FormDefinition;
use App\Models\FormResponse;
use App\Models\ReportTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/** Matriz 2, renglones 63 (informe normal de un clic), 65 (gráficas) y 68 (campos libres). */
class InformesVariosTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    public function test_plantilla_de_informe_normal(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $service = $this->service('RX de tórax');
        $this->actingAs($medico)->postJson('/report-templates', [
            'name' => 'Tórax normal', 'kind' => 'plantilla', 'study_type_id' => $service->id, 'is_normal' => true,
            'tecnica' => 'Proyección PA.', 'body' => 'Campos pulmonares sin alteraciones.', 'impresion' => 'Estudio sin alteraciones.',
        ])->assertCreated()->assertJsonPath('template.is_normal', true);
        // Una frase no puede ser «informe normal».
        $this->actingAs($medico)->postJson('/report-templates', ['name' => 'Frase', 'kind' => 'frase', 'body' => 'x', 'is_normal' => true])
            ->assertCreated()->assertJsonPath('template.is_normal', false);

        $list = $this->actingAs($medico)->getJson('/report-templates?study_type_id='.$service->id)->assertOk()->json('templates');
        $normal = collect($list)->firstWhere('name', 'Tórax normal');
        $this->assertTrue($normal['is_normal']);
        $this->assertTrue($normal['mine']);
        $this->assertSame(1, ReportTemplate::where('is_normal', true)->count());
    }

    public function test_grafica_del_reporte_personalizado(): void
    {
        $this->assertSame('pastel', ReportBuilder::validateDefinition(['source' => 'estudios', 'group_by' => ['modalidad'], 'chart' => 'pastel'])['chart']);
        $this->assertSame('tabla', ReportBuilder::validateDefinition(['source' => 'estudios', 'group_by' => ['modalidad'], 'chart' => '<script>'])['chart']);
        $admin = $this->user(UserRole::ADMIN);
        $this->study([$this->service('TC')], $this->user(UserRole::MEDICO));
        $res = $this->actingAs($admin)->postJson('/informes/reportes/run', ['definition' => ['source' => 'estudios', 'group_by' => ['modalidad'], 'chart' => 'barras']])
            ->assertOk();
        $this->assertSame(['Modalidad', 'Cantidad'], $res->json('headers'));
        $this->actingAs($admin)->post('/informes/reportes', ['name' => 'Productividad', 'definition' => ['source' => 'informes', 'group_by' => ['autor'], 'chart' => 'lineas']])
            ->assertSessionHasNoErrors();
        $this->assertSame('lineas', \App\Models\CustomReport::firstOrFail()->definition['chart']);
    }

    public function test_campos_libres_del_ris_con_nombres_del_administrador(): void
    {
        $fields = [['key' => 'cama', 'label' => 'Cama de urgencias', 'type' => 'text'], ['key' => 'aseguradora_ref', 'label' => 'Referencia de la aseguradora', 'type' => 'text']];
        $this->actingAs($this->user(UserRole::MEDICO))->post('/informes/formularios', ['name' => 'Datos administrativos', 'purpose' => 'campos', 'fields' => $fields])->assertForbidden();
        $this->actingAs($this->user(UserRole::ADMIN))->post('/informes/formularios', ['name' => 'Datos administrativos', 'purpose' => 'campos', 'fields' => $fields])
            ->assertSessionHasNoErrors();
        $form = FormDefinition::where('purpose', 'campos')->firstOrFail();
        $study = $this->study([$this->service('US abdominal')], $this->user(UserRole::MEDICO));

        $recepcion = $this->user(UserRole::RECEPCION);
        $this->actingAs($recepcion)->getJson("/studies/{$study->id}/forms")->assertOk()->assertJsonPath('forms.0.purpose', 'campos');
        $this->actingAs($recepcion)->postJson("/studies/{$study->id}/forms/{$form->id}", ['data' => ['cama' => 'U-3', 'aseguradora_ref' => 'REF-001']])->assertCreated();
        $this->actingAs($this->user(UserRole::DEPENDENCIA))->postJson("/studies/{$study->id}/forms/{$form->id}", ['data' => ['cama' => 'x']])->assertForbidden();
        $r = FormResponse::firstOrFail();
        $this->assertSame('U-3', $r->data['cama']);
        $this->assertStringContainsString('Cama de urgencias', FormSchema::toText($r->fields_snapshot, $r->data));
    }
}
