<?php

namespace Tests\Feature\Informes;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\CustomReport;
use App\Models\Equipment;
use App\Models\Study;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Cédula 121, 123, 68 y 131: administración de informes con historial y filtros, reportes previos
 * en la ventana de interpretación, notas de colaboración con estado en línea y reportes propios.
 */
class ReportWorkspaceTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    /** Paciente con un estudio previo firmado (dos versiones) y uno actual en borrador. */
    private function patientWithHistory(): array
    {
        $m = $this->user(UserRole::MEDICO);
        $torax = $this->service('Tórax PA');
        $prev = $this->study([$torax], $m);
        $prev->update(['study_date' => now()->subMonths(6)]);
        $this->saveReport($m, $prev, $torax, 'Primera versión.');
        $this->saveReport($m, $prev, $torax, 'Segunda versión: sin consolidaciones.');
        $this->approveReport($m, $this->current($prev, $torax));
        $now = Study::create(['patient_id' => $prev->patient_id, 'branch_id' => $this->branch->id, 'payer_id' => $prev->payer_id,
            'radiologist_id' => $m->id, 'study_date' => now(), 'status' => StudyStatus::EN_PROCESO]);
        $now->studyTypes()->attach($torax->id);
        $this->saveReport($m, $now, $torax, 'Borrador actual.');

        return [$m, $torax, $prev, $now];
    }

    public function test_reportes_previos_en_la_misma_ventana(): void
    {
        [$m, , $prev, $now] = $this->patientWithHistory();
        $res = $this->actingAs($m)->getJson("/studies/{$now->id}/prior-reports")->assertOk();
        $this->assertCount(1, $res->json('reports'));
        $this->assertSame($prev->id, $res->json('reports.0.study_id'));
        $this->assertSame('Segunda versión: sin consolidaciones.', $res->json('reports.0.text'));
        $this->assertTrue($res->json('reports.0.approved'));

        // Recepción ve el previo firmado pero no borradores; del actual, nada que listar.
        $recep = $this->user(UserRole::RECEPCION);
        $this->actingAs($recep)->getJson("/studies/{$prev->id}/prior-reports")->assertOk()->assertJsonCount(0, 'reports');
        // Otra sede no ve al paciente.
        $other = Branch::create(['name' => 'Otra sede']);
        $foreign = $this->user(UserRole::RECEPCION);
        $foreign->update(['branch_id' => $other->id]);
        $this->actingAs($foreign)->getJson("/studies/{$now->id}/prior-reports")->assertNotFound();
    }

    public function test_administracion_de_informes_filtra_y_muestra_historial(): void
    {
        [$m, $torax, $prev, $now] = $this->patientWithHistory();
        $eq = Equipment::create(['branch_id' => $this->branch->id, 'modality_id' => $torax->modality_id, 'name' => 'Sala 1', 'code' => 'S1']);
        $prev->update(['equipment_id' => $eq->id]);

        $this->actingAs($m)->get('/informes')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('Informes/Administracion')->has('rows', 2));
        $this->actingAs($m)->get('/informes?state=aprobado')->assertInertia(fn (AssertableInertia $p) => $p
            ->has('rows', 1)->where('rows.0.study_id', $prev->id)->where('rows.0.versions', 2));
        $this->actingAs($m)->get("/informes?equipment_id={$eq->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('rows', 1));
        $this->actingAs($m)->get('/informes?description=tórax&patient=Ficticio&from='.now()->subYear()->toDateString())
            ->assertInertia(fn (AssertableInertia $p) => $p->has('rows', 2));
        $this->actingAs($m)->get('/informes?description=rodilla')->assertInertia(fn (AssertableInertia $p) => $p->has('rows', 0));
        $this->actingAs($m)->get("/informes?radiologist_id={$m->id}&modality_id={$torax->modality_id}")->assertInertia(fn (AssertableInertia $p) => $p->has('rows', 2));

        // Recepción solo ve lo firmado.
        $this->actingAs($this->user(UserRole::RECEPCION))->get('/informes')->assertInertia(fn (AssertableInertia $p) => $p->has('rows', 1));

        $id = $this->current($prev, $torax)->id;
        $v = $this->actingAs($m)->getJson("/informes/{$id}/versiones")->assertOk()->json('versions');
        $this->assertSame([2, 1], array_column($v, 'version'));
        $this->assertTrue($v[0]['is_current']);
    }

    public function test_notas_de_colaboracion_y_estado_en_linea(): void
    {
        [$m, , , $now] = $this->patientWithHistory();
        $tec = $this->user(UserRole::TECNICO);
        $since = now()->subSecond()->toIso8601String();
        $this->actingAs($tec)->postJson("/studies/{$now->id}/collab-notes", ['body' => 'Paciente con movimiento, repetir proyección lateral.'])
            ->assertCreated()->assertJsonPath('notes.0.body', 'Paciente con movimiento, repetir proyección lateral.');

        $feed = $this->actingAs($m)->getJson('/informes/feed?ids[]='.$now->id.'&since='.urlencode($since))->assertOk();
        // Igual si la hora llega en UTC, como la manda el navegador (toISOString).
        $utc = now()->subSecond()->utc()->format('Y-m-d\\TH:i:s.v\\Z');
        $this->assertEquals(1, $this->actingAs($m)->getJson('/informes/feed?ids[]='.$now->id.'&since='.urlencode($utc))->json("new_notes.{$now->id}"));
        $this->assertSame(StudyStatus::EN_REVISION->value, $feed->json('studies.0.status'));
        $this->assertEquals(1, $feed->json("new_notes.{$now->id}"));

        // Un estudio de otra sede no aparece en el feed de recepción.
        $other = Branch::create(['name' => 'Otra']);
        $foreign = $this->user(UserRole::RECEPCION);
        $foreign->update(['branch_id' => $other->id]);
        $this->actingAs($foreign)->getJson('/informes/feed?ids[]='.$now->id)->assertOk()->assertJsonCount(0, 'studies');
        $this->actingAs($foreign)->postJson("/studies/{$now->id}/collab-notes", ['body' => 'x'])->assertNotFound();
    }

    public function test_reportes_personalizados_agrupa_exporta_y_guarda(): void
    {
        $this->patientWithHistory();
        $admin = $this->user(UserRole::ADMIN);
        $def = ['source' => 'informes', 'columns' => [], 'group_by' => ['estado_informe'], 'filters' => []];
        $res = $this->actingAs($admin)->postJson('/informes/reportes/run', ['definition' => $def])->assertOk();
        $this->assertSame(['Estado del informe', 'Cantidad'], $res->json('headers'));
        $this->assertEqualsCanonicalizing([['Firmado', 1], ['Borrador', 1]], $res->json('rows'));

        $detail = ['source' => 'estudios', 'columns' => ['folio', 'paciente', 'servicio', 'no_existe'], 'group_by' => [], 'filters' => ['from' => now()->subDay()->toDateString()]];
        $res = $this->actingAs($admin)->postJson('/informes/reportes/run', ['definition' => $detail])->assertOk();
        $this->assertSame(['Folio', 'Paciente', 'Servicio'], $res->json('headers'));
        $this->assertSame(1, $res->json('total'));

        $csv = $this->actingAs($admin)->postJson('/informes/reportes/export', ['definition' => $def, 'name' => 'por estado'])->assertOk();
        $this->assertStringContainsString('"Estado del informe",Cantidad', $csv->getContent());
        $this->assertStringContainsString('Firmado,1', $csv->getContent());

        $this->actingAs($admin)->post('/informes/reportes', ['name' => 'Por estado', 'definition' => $def])->assertRedirect();
        $this->assertSame(1, CustomReport::count());
        $this->actingAs($admin)->postJson('/informes/reportes/run', ['definition' => ['source' => 'x']])->assertStatus(422);
        $this->actingAs($this->user(UserRole::MEDICO))->postJson('/informes/reportes/run', ['definition' => $def])->assertForbidden();
    }
}
