<?php

namespace Tests\Feature;

use App\Domain\Matriz2\ScanResolver;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Hl7PatientIdentifier;
use App\Models\PatientCoverage;
use App\Models\ResultToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Matriz 2, renglones 13, 41, 57 y 58: búsqueda con dos números de paciente, lector de códigos (etiqueta,
 * tarjeta, QR del resultado, credencial del asegurado) y búsqueda de personas por el titular del seguro.
 */
class Matriz2BusquedaYLectorTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private User $recepcion;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recepcion = $this->staff(UserRole::RECEPCION, $this->main);
    }

    /** @return list<int> */
    private function ids(array $filters): array
    {
        $ids = [];
        $this->actingAs($this->recepcion)->get(route('worklist', $filters))->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$ids) {
                $ids = collect($page->toArray()['props']['studies'])->pluck('id')->sort()->values()->all();
            });

        return $ids;
    }

    public function test_dos_numeros_de_paciente_traen_los_estudios_de_ambos(): void
    {
        $a1 = $this->studyIn($this->main);
        $a2 = $this->studyIn($this->main, at: now()->subMonths(3)->toDateTimeString());
        $a2->update(['patient_id' => $a1->patient_id]);
        $b = $this->studyIn($this->main);
        $otro = $this->studyIn($this->main);

        $want = collect([$a1->id, $a2->id, $b->id])->sort()->values()->all();
        $this->assertSame($want, $this->ids(['search' => "{$a1->patient_id}, {$b->patient_id}"]));
        $this->assertSame($want, $this->ids(['search' => "EXP-{$a1->patient_id} {$b->patient_id}"]));
        $this->assertNotContains($otro->id, $this->ids(['search' => "{$a1->patient_id} {$b->patient_id}"]));
        // Folio de estudio (código de barras de la etiqueta).
        $this->assertSame([$otro->id], $this->ids(['search' => "EST-{$otro->id}"]));
        // Identificador de otro sistema (HL7).
        Hl7PatientIdentifier::create(['patient_id' => $b->patient_id, 'authority' => 'HIS', 'value' => '880077', 'type' => 'MR']);
        $this->assertSame([$b->id], $this->ids(['search' => '880077']));
    }

    public function test_el_lector_reconoce_lo_que_el_sistema_imprime_y_la_credencial(): void
    {
        $study = $this->studyIn($this->main);
        $resolver = app(ScanResolver::class);

        $this->assertSame(['kind' => 'study', 'query' => "EST-{$study->id}", 'label' => "Estudio #{$study->id}"], $resolver->resolve("EST-{$study->id}"));
        // Tarjeta de cliente frecuente: expediente a seis dígitos.
        $this->assertSame("EXP-{$study->patient_id}", $resolver->resolve(str_pad((string) $study->patient_id, 6, '0', STR_PAD_LEFT))['query']);
        // QR del PDF de resultados: URL del portal con token (no se gasta).
        $token = ResultToken::issueFor($study, 24, ResultToken::CHANNEL_PDF);
        $res = $resolver->resolve($token->url());
        $this->assertSame("EST-{$study->id}", $res['query']);
        $this->assertNull($token->fresh()->used_at ?? null);
        // Credencial del asegurado y CURP del titular.
        PatientCoverage::create(['patient_id' => $study->patient_id, 'member_number' => 'AF-2026-001', 'holder_name' => 'TITULAR FICTICIO', 'holder_relationship' => 'conyuge', 'holder_curp' => 'XEXX010101HDFXXX04']);
        $this->assertSame("EXP-{$study->patient_id}", $resolver->resolve('AF-2026-001')['query']);
        $this->assertSame("EXP-{$study->patient_id}", $resolver->resolve('xexx010101hdfxxx04')['query']);
        $this->assertSame('none', $resolver->resolve('codigo-que-no-existe')['kind']);

        // Por HTTP: quien ve la lista; queda en bitácora.
        $this->actingAs($this->recepcion)->postJson('/escaneo/resolver', ['code' => 'AF-2026-001'])->assertOk()
            ->assertJson(['kind' => 'patient', 'query' => "EXP-{$study->patient_id}"]);
        $this->assertTrue(AuditLog::where('action', 'SCAN_RESOLVED')->where('user_id', $this->recepcion->id)->exists());
        $this->actingAs($this->staff(UserRole::DOCTOR, null))->postJson('/escaneo/resolver', ['code' => 'AF-2026-001'])->assertForbidden();
    }

    public function test_la_etiqueta_de_admision_lleva_el_codigo_de_barras_del_folio(): void
    {
        $study = $this->studyIn($this->main);
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);
        $route = collect(\Illuminate\Support\Facades\Route::getRoutes())->first(fn ($r) => str_contains($r->uri(), 'etiqueta') && in_array('GET', $r->methods()));
        $this->assertNotNull($route, 'ruta de la etiqueta');
        $html = view('pdf.etiqueta-admision', [
            'study' => $study, 'patient' => $study->patient, 'services' => 'RM de prueba', 'copies' => 1,
            'barcode' => 'data:image/svg+xml;base64,'.base64_encode(\App\Support\Code128::svg('EST-'.$study->id, 30)),
            'doc' => \App\Support\Impresos\PrintBrand::for($study->branch),
        ])->render();
        $this->assertStringContainsString("EST-{$study->id}", $html);
        $this->assertStringContainsString('data:image/svg+xml;base64,', $html);
    }

    public function test_buscar_personas_por_el_titular_del_seguro(): void
    {
        $study = $this->studyIn($this->main);
        $this->studyIn($this->main);
        $admin = $this->staff(UserRole::ADMIN, null);

        // Alta de la cobertura: quien edita pacientes; la Dependencia o el referente no.
        $this->actingAs($admin)->postJson("/pacientes/{$study->patient_id}/coberturas", [
            'member_number' => 'POL-77', 'holder_name' => 'Roberto Titular Ficticio', 'holder_relationship' => 'hijo',
        ])->assertCreated();
        $this->actingAs($this->staff(UserRole::DOCTOR, null))->postJson("/pacientes/{$study->patient_id}/coberturas", ['member_number' => 'X1'])->assertForbidden();
        $this->assertTrue(AuditLog::where('action', 'PATIENT_COVERAGE_ADDED')->where('patient_id', $study->patient_id)->exists());

        // La lista de trabajo encuentra el estudio por el nombre del titular.
        $this->assertSame([$study->id], $this->ids(['search' => 'titular roberto']));
        // El autocompletado de pacientes lo ofrece y dice quién es el titular.
        $rows = $this->actingAs($this->recepcion)->getJson('/patients/autocomplete?q=Roberto Titular')->json();
        $row = collect($rows)->firstWhere('id', $study->patient_id);
        $this->assertNotNull($row);
        $this->assertStringContainsString('titular: Roberto Titular Ficticio', $row['holder']);

        $coverage = PatientCoverage::first();
        $this->actingAs($admin)->deleteJson("/pacientes/{$study->patient_id}/coberturas/{$coverage->id}")->assertOk();
        $this->assertSame(0, PatientCoverage::count());
    }
}
