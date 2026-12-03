<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Interpretation;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Paridad por nivel, punto 1 (PA-01, decisión de producto, 2026-10-24): Recepción imprime y descarga en mostrador el
 * PDF del reporte aprobado, como en el sistema anterior. Entra a Procedimientos en solo lectura: ve lo
 * aprobado, nunca los borradores, no aprueba y no toca el procedimiento. Todo ficticio.
 */
class ParidadRecepcionResultadosTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    /** Estudio con un reporte aprobado por su radiólogo asignado. */
    private function approvedStudy(): array
    {
        $radiologo = $this->user(UserRole::MEDICO);
        $service = $this->service('Tórax simple');
        $study = $this->study([$service], $radiologo);
        $this->saveReport($radiologo, $study, $service, 'Tórax sin alteraciones.');
        $this->approveReport($radiologo, $this->current($study, $service))->assertSessionHasNoErrors();

        return [$study->fresh(), $this->current($study, $service)];
    }

    public function test_recepcion_consulta_pero_no_tiene_los_permisos_del_procedimiento(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);

        $this->assertTrue(Gate::forUser($recepcion)->allows('consultar-interpretaciones'));
        $this->assertFalse(Gate::forUser($recepcion)->allows('ver-interpretaciones'));
        $this->assertFalse(Gate::forUser($recepcion)->allows('aprobar-interpretacion'));
        $this->assertFalse(Gate::forUser($recepcion)->allows('escribir-interpretacion'));
    }

    public function test_recepcion_entra_a_procedimientos_y_ve_lo_aprobado(): void
    {
        [$study] = $this->approvedStudy();
        $recepcion = $this->user(UserRole::RECEPCION);

        $this->actingAs($recepcion)->get('/interpretations')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Interpretations')
                ->where('auth.views', fn ($views) => $views['menu.interpretaciones'] === true
                    && $views['proc.interpretacion'] === true && $views['proc.materiales'] === false)
                ->where('auth.can.consultar_interpretaciones', true)
                ->where('studies.0.id', $study->id)
                ->where('studies.0.interpretations.0.status', StudyStatus::APROBADO->value));
    }

    public function test_recepcion_no_recibe_borradores_en_la_bandeja(): void
    {
        $radiologo = $this->user(UserRole::MEDICO);
        $service = $this->service('Abdomen');
        $study = $this->study([$service], $radiologo);
        $this->saveReport($radiologo, $study, $service, 'Texto en borrador.');

        // MF-04: la Dependencia ve solo su convenio; se liga al del estudio.
        $payer = \App\Models\Payer::firstOrCreate(['name' => 'Convenio de prueba']);
        $study->update(['payer_id' => $payer->id]);
        foreach ([UserRole::RECEPCION, UserRole::DEPENDENCIA] as $role) {
            $user = $this->user($role);
            $user->forceFill(['payer_id' => $role === UserRole::DEPENDENCIA ? $payer->id : null])->save();
            $this->actingAs($user)->get('/interpretations')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('studies.0.id', $study->id)
                    ->has('studies.0.interpretations', 0));
        }

        // El médico sí lo recibe para seguir redactando.
        $this->actingAs($radiologo)->get('/interpretations')
            ->assertInertia(fn (Assert $page) => $page->has('studies.0.interpretations', 1));
    }

    public function test_recepcion_imprime_el_pdf_aprobado_y_el_combinado(): void
    {
        [$study, $report] = $this->approvedStudy();
        $recepcion = $this->user(UserRole::RECEPCION);

        $this->actingAs($recepcion)->get(route('interpretations.pdf', $report->id))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($recepcion)->get(route('studies.interpretations.pdf', $study->id))
            ->assertOk()->assertHeader('content-type', 'application/pdf');

        $this->assertDatabaseHas('audit_log', ['user_id' => $recepcion->id, 'action' => 'INTERPRETATION_PDF_VIEW', 'study_id' => $study->id]);
    }

    public function test_recepcion_no_imprime_un_borrador(): void
    {
        $radiologo = $this->user(UserRole::MEDICO);
        $service = $this->service('Columna');
        $study = $this->study([$service], $radiologo);
        $this->saveReport($radiologo, $study, $service, 'Borrador.');
        $recepcion = $this->user(UserRole::RECEPCION);

        $this->actingAs($recepcion)->get(route('interpretations.pdf', $this->current($study, $service)->id))->assertForbidden();
        $this->actingAs($recepcion)->get(route('studies.interpretations.pdf', $study->id))->assertNotFound();
    }

    public function test_recepcion_de_otra_sede_no_imprime(): void
    {
        [$study, $report] = $this->approvedStudy();
        $otra = Branch::create(['name' => 'Otra sede de prueba']);
        $ajena = User::create([
            'name' => 'Recepción ajena', 'email' => 'ajena'.uniqid().'@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::RECEPCION->value, 'branch_id' => $otra->id,
        ]);

        $this->actingAs($ajena)->get(route('interpretations.pdf', $report->id))->assertForbidden();
        $this->actingAs($ajena)->get(route('studies.interpretations.pdf', $study->id))->assertForbidden();
    }

    public function test_recepcion_no_aprueba_ni_toca_el_procedimiento(): void
    {
        $radiologo = $this->user(UserRole::MEDICO);
        $service = $this->service('Rodilla');
        $study = $this->study([$service], $radiologo);
        $this->saveReport($radiologo, $study, $service, 'Borrador de rodilla.');
        $recepcion = $this->user(UserRole::RECEPCION);

        $this->approveReport($recepcion, $this->current($study, $service))->assertForbidden();
        $this->actingAs($recepcion)->put(route('procedures.materials', $study->id), ['materials' => []])->assertForbidden();
        $this->actingAs($recepcion)->post(route('procedures.diagnoses.store', $study->id), [])->assertForbidden();
        $this->actingAs($recepcion)->get(route('report-templates.index'))->assertForbidden();
        $this->assertSame(StudyStatus::EN_REVISION, Study::find($study->id)->status);
    }

    public function test_el_aprobado_no_se_corrige_desde_recepcion(): void
    {
        [$study, $report] = $this->approvedStudy();
        $recepcion = $this->user(UserRole::RECEPCION);

        $this->actingAs($recepcion)->post(route('interpretations.store'), [
            'study_id' => $study->id, 'study_type_id' => $report->study_type_id, 'text' => 'Cambio no autorizado.',
        ])->assertForbidden();

        $this->assertSame(1, Interpretation::where('study_id', $study->id)->count());
    }
}
