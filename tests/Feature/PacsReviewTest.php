<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\PacsStudy;
use App\Models\PacsStudyLink;
use App\Models\Setting;
use App\Models\StudyType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\FakesOrthanc;
use Tests\TestCase;

/**
 * Bandeja de ligado PACS: permisos, confirmar, reasignar, descartar y volver a automático, con bitácora y
 * sin que el comando pise lo que decidió una persona. Datos ficticios.
 */
class PacsReviewTest extends TestCase
{
    use BuildsPortalFixtures;
    use FakesOrthanc;
    use RefreshDatabase;

    private StudyType $rm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Setting::flushCache();
        $this->setUpPortalFixtures();
        $this->setUpOrthanc();
        $this->rm = $this->studyTypeFor('RM', 'Resonancia magnética de rodilla');
        // PA-15: «Ligado PACS» está apagado por omisión salvo para el Admin; aquí se enciende por plantilla
        // de rol para probar la bandeja con el personal que la usaría.
        foreach ([\App\Enums\UserRole::ADMINISTRATIVO, \App\Enums\UserRole::RECEPCION, \App\Enums\UserRole::TECNICO, \App\Enums\UserRole::MEDICO] as $role) {
            \App\Models\RoleViewSetting::create(['role' => $role->value, 'view_key' => 'menu.pacs', 'capability' => 'ver', 'enabled' => true]);
        }
    }

    /** Un estudio DICOM que queda en revisión (solo nombre + fecha) y su candidato. */
    private function pendingReview(): array
    {
        $patient = $this->patient(['first_name' => 'Carla', 'paternal_last_name' => 'Núñez', 'maternal_last_name' => 'Peña']);
        $study = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $this->orthancStudy(['uid' => '1.2.826.0.2.1', 'name' => 'NUNEZ PENA^CARLA', 'date' => '20230510']);
        $this->artisan('rad:pacs-ligar')->assertSuccessful();
        $pacs = PacsStudy::sole();
        $this->assertSame(PacsStudy::REVIEW, $pacs->state);

        return [$pacs, $study, $patient];
    }

    public function test_permisos_de_la_bandeja(): void
    {
        $this->pendingReview();

        $this->actingAs($this->staff(UserRole::RECEPCION))->get('/imagenes/revision')->assertOk()
            ->assertInertia(fn ($p) => $p->component('PacsRevision')->where('counts.review', 1)->has('items', 1)
                ->where('items.0.dicom.patient_name', 'NUNEZ PENA CARLA')->has('items.0.candidates', 1));
        $this->assertDatabaseHas('audit_log', ['action' => 'PACS_REVIEW_VIEW']);

        foreach ([UserRole::CAPTURISTA, UserRole::DEPENDENCIA, UserRole::DOCTOR] as $role) {
            $this->actingAs($this->staff($role))->get('/imagenes/revision')->assertForbidden();
            $this->post('/imagenes/revision/1/confirmar', ['study_ids' => [1]])->assertForbidden();
        }
    }

    public function test_confirmar_liga_fija_la_decision_y_queda_en_bitacora(): void
    {
        [$pacs, $study] = $this->pendingReview();
        $user = $this->staff(UserRole::TECNICO);

        $this->actingAs($user)->post("/imagenes/revision/{$pacs->id}/confirmar", ['study_ids' => [$study->id]])->assertRedirect();

        $pacs->refresh();
        $this->assertSame(PacsStudy::LINKED, $pacs->state);
        $this->assertSame($user->id, $pacs->reviewed_by);
        $this->assertSame(PacsStudyLink::CONFIRMED, PacsStudyLink::sole()->status);
        $this->assertSame('1.2.826.0.2.1', $study->fresh()->pacs_study_uid);
        $log = AuditLog::where('action', 'PACS_LINK_CONFIRMED')->sole();
        $this->assertSame(['study_ids' => [$study->id]], $log->new_values);
        $this->assertSame(['study_ids' => []], $log->old_values);

        // El comando vuelve a pasar (cambios nuevos y reintentos) y no toca la decisión humana.
        $this->orthancChanges[] = ['ChangeType' => 'StableStudy', 'ID' => $pacs->orthanc_id, 'ResourceType' => 'Study', 'Seq' => ++$this->orthancSeq];
        $this->artisan('rad:pacs-ligar', ['--todo' => true])->assertSuccessful();
        $this->assertSame(PacsStudyLink::CONFIRMED, PacsStudyLink::sole()->status);
        $this->assertSame(PacsStudy::LINKED, $pacs->fresh()->state);
    }

    public function test_no_se_confirma_con_estudios_de_dos_pacientes(): void
    {
        [$pacs, $study] = $this->pendingReview();
        $otro = $this->appStudy($this->patient(['first_name' => 'Otro']), '2023-05-10', [$this->rm]);

        $this->actingAs($this->staff(UserRole::ADMIN))
            ->post("/imagenes/revision/{$pacs->id}/confirmar", ['study_ids' => [$study->id, $otro->id]])
            ->assertSessionHasErrors('study_ids');
        $this->assertSame(0, PacsStudyLink::count());
    }

    public function test_reasignar_cambia_la_liga_y_recalcula_los_uid(): void
    {
        $patient = $this->patient(['first_name' => 'Daniel', 'paternal_last_name' => 'Ortiz', 'maternal_last_name' => 'Vega']);
        $wrong = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $right = $this->appStudy($patient, '2023-05-11', [$this->rm]);
        $this->orthancStudy(['uid' => '1.2.826.0.2.2', 'patient_id' => (string) $patient->id, 'name' => 'ORTIZ VEGA^DANIEL', 'date' => '20230510']);
        $this->artisan('rad:pacs-ligar')->assertSuccessful();
        $this->assertSame('1.2.826.0.2.2', $wrong->fresh()->pacs_study_uid);
        $pacs = PacsStudy::sole();

        $this->actingAs($this->staff(UserRole::ADMINISTRATIVO))
            ->post("/imagenes/revision/{$pacs->id}/reasignar", ['study_id' => $right->id])->assertRedirect();

        $this->assertNull($wrong->fresh()->pacs_study_uid);
        $this->assertSame('1.2.826.0.2.2', $right->fresh()->pacs_study_uid);
        $this->assertSame('manual', $pacs->fresh()->matched_by);
        $log = AuditLog::where('action', 'PACS_LINK_REASSIGNED')->sole();
        $this->assertSame([$wrong->id], $log->old_values['study_ids']);
        $this->assertSame([$right->id], $log->new_values['study_ids']);

        // Vista previa del folio para reasignar.
        $this->getJson("/imagenes/revision/folio/{$right->id}")->assertOk()->assertJsonPath('patient.id', $patient->id);
    }

    public function test_descartar_quita_las_ligas_y_volver_a_automatico_reempareja(): void
    {
        $patient = $this->patient(['first_name' => 'Elena', 'paternal_last_name' => 'Ibarra', 'maternal_last_name' => 'Cruz']);
        $study = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $this->orthancStudy(['uid' => '1.2.826.0.2.3', 'patient_id' => (string) $patient->id, 'name' => 'IBARRA CRUZ^ELENA', 'date' => '20230510']);
        $this->artisan('rad:pacs-ligar')->assertSuccessful();
        $pacs = PacsStudy::sole();
        $admin = $this->staff(UserRole::ADMIN);

        $this->actingAs($admin)->post("/imagenes/revision/{$pacs->id}/descartar", ['motivo' => ''])->assertSessionHasErrors('motivo');
        $this->post("/imagenes/revision/{$pacs->id}/descartar", ['motivo' => 'Estudio de prueba del equipo'])->assertRedirect();
        $this->assertSame(PacsStudy::IGNORED, $pacs->fresh()->state);
        $this->assertSame(0, PacsStudyLink::count());
        $this->assertNull($study->fresh()->pacs_study_uid);
        $this->assertDatabaseHas('audit_log', ['action' => 'PACS_LINK_DISCARDED', 'model_id' => $pacs->id]);

        $this->post("/imagenes/revision/{$pacs->id}/reabrir")->assertRedirect();
        $this->assertSame(PacsStudy::LINKED, $pacs->fresh()->state);
        $this->assertNull($pacs->fresh()->reviewed_at);
        $this->assertSame('1.2.826.0.2.3', $study->fresh()->pacs_study_uid);
        $this->assertDatabaseHas('audit_log', ['action' => 'PACS_LINK_REOPENED', 'model_id' => $pacs->id]);
    }
}
