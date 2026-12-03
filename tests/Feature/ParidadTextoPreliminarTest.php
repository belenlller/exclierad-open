<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Interpretation;
use App\Models\InterpretationPreliminary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Paridad por nivel, punto 8 (PA-14, pregunta 7): el técnico y Recepción guardan un texto preliminar,
 * de trabajo. No es una interpretación: no se
 * aprueba ni sale en el PDF; el radiólogo lo ve y lo usa de base. Todo ficticio.
 */
class ParidadTextoPreliminarTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private function guardar($user, $study, string $text = 'Hallazgo preliminar ficticio')
    {
        return $this->actingAs($user)->post(route('interpretations.preliminary'), [
            'study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'text' => $text,
        ]);
    }

    public function test_tecnico_y_recepcion_guardan_el_preliminar_sin_cambiar_el_estado_del_estudio(): void
    {
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);

        $this->guardar($this->staff(UserRole::TECNICO, $this->main), $study)->assertSessionHasNoErrors();
        $this->guardar($this->staff(UserRole::RECEPCION, $this->main), $study, 'Texto corregido')->assertSessionHasNoErrors();

        $this->assertSame(1, InterpretationPreliminary::count());
        $this->assertSame('Texto corregido', InterpretationPreliminary::first()->text);
        $this->assertSame(0, Interpretation::count(), 'el preliminar no crea interpretación');
        // MF-02: sin borrador del médico, el estudio sigue pendiente de interpretar.
        $this->assertSame(StudyStatus::EN_PROCESO, $study->fresh()->status);
        $this->assertSame(2, AuditLog::where('action', 'INTERPRETATION_PRELIMINARY_SAVE')->count());
    }

    public function test_el_borrador_del_medico_si_pasa_el_estudio_a_en_revision(): void
    {
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $this->guardar($this->staff(UserRole::TECNICO, $this->main), $study)->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::EN_PROCESO, $study->fresh()->status);

        $this->actingAs($this->staff(UserRole::MEDICO, $this->main))->post(route('interpretations.store'), [
            'study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'text' => 'Borrador ficticio del médico',
        ])->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::EN_REVISION, $study->fresh()->status);
    }

    public function test_otros_roles_no_guardan_preliminar(): void
    {
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        foreach ([UserRole::MEDICO, UserRole::CAPTURISTA, UserRole::DEPENDENCIA] as $role) {
            $this->guardar($this->staff($role, $this->main), $study)->assertForbidden();
        }
        $this->assertSame(0, InterpretationPreliminary::count());
    }

    public function test_no_se_guarda_sobre_un_reporte_aprobado_ni_de_otra_sede(): void
    {
        $study = $this->studyIn($this->main, StudyStatus::APROBADO);
        Interpretation::create(['study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'text' => 'Oficial',
            'kind' => 'oficial', 'is_current' => true, 'version' => 1, 'status' => StudyStatus::APROBADO->value]);
        $this->guardar($this->staff(UserRole::TECNICO, $this->main), $study)->assertSessionHasErrors('error');

        $ajeno = $this->studyIn($this->other, StudyStatus::EN_PROCESO);
        $this->guardar($this->staff(UserRole::TECNICO, $this->main), $ajeno)->assertNotFound();
        $this->assertSame(0, InterpretationPreliminary::count());
    }

    public function test_el_radiologo_lo_ve_y_la_dependencia_no(): void
    {
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $this->guardar($this->staff(UserRole::TECNICO, $this->main), $study)->assertSessionHasNoErrors();

        $this->actingAs($this->staff(UserRole::MEDICO, $this->main))->get('/interpretations')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('studies.0.preliminaries.0.text', 'Hallazgo preliminar ficticio'));
        $this->actingAs($this->staff(UserRole::DEPENDENCIA, $this->main))->get('/interpretations')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->missing('studies.0.preliminaries'));
    }
}
