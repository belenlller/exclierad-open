<?php

namespace Tests\Feature;

use App\Domain\Workflow\ExamProgress;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Events\StudyAdmitted;
use App\Events\StudyExamCompleted;
use App\Events\StudyExamStarted;
use App\Models\AuditLog;
use App\Models\ConsentForm;
use App\Models\Patient;
use App\Models\Study;
use App\Models\StudyNote;
use App\Models\StudyProtocol;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Cédula 80, 96, 100, 105, 108, 110, 116 y 140: las seis etapas del estudio (citado, admitido, en proceso,
 * terminado, cancelado, diferido), el protocolo que guía al técnico, las notas por etapa, el paciente no
 * identificado de urgencias y la prioridad.
 */
class RisFlujoEtapasTest extends TestCase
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

    private function stage(Study $study): WorkflowStage
    {
        return WorkflowStage::for($study->fresh());
    }

    public function test_recorre_las_seis_etapas_de_la_cedula(): void
    {
        Event::fake([StudyAdmitted::class, StudyExamStarted::class, StudyExamCompleted::class]);
        $this->actingAs($this->recepcion)->post(route('agenda.store'), $this->appointment($this->main, ['notes' => 'Ayuno de 6 horas']))
            ->assertSessionHasNoErrors();
        $study = Study::firstOrFail();
        $this->assertSame(WorkflowStage::CITADO, $this->stage($study));

        // Recepción guarda la cita: el paciente llegó.
        $this->actingAs($this->recepcion)->put(route('studies.update', $study->id), [
            'patient_id' => $study->patient_id, 'payer_id' => $study->payer_id, 'study_date' => $study->study_date->toDateTimeString(),
            'study_type_ids' => [$this->studyType->id], 'notes' => 'Ayuno de 6 horas. Llega con estudios previos',
            'technician_id' => $this->tecnico->id, 'doctor_id' => null, 'radiologist_id' => null,
        ])->assertSessionHasNoErrors();
        $this->assertSame(WorkflowStage::ADMITIDO, $this->stage($study));
        $this->assertNotNull($study->fresh()->admitted_at);
        Event::assertDispatched(StudyAdmitted::class, fn ($e) => $e->study->is($study));

        $this->actingAs($this->tecnico)->postJson(route('studies.flow.start', $study))->assertOk()
            ->assertJsonPath('stage.value', 'en_proceso');
        Event::assertDispatched(StudyExamStarted::class);

        $this->actingAs($this->tecnico)->postJson(route('studies.flow.complete', $study))->assertOk()
            ->assertJsonPath('stage.value', 'terminado')->assertJsonPath('stage.label', 'Terminado');
        Event::assertDispatched(StudyExamCompleted::class);
        $this->assertSame(StudyStatus::EN_PROCESO, $study->fresh()->status, 'El estado del reporte no cambia');

        // Cancelado y diferido.
        $otra = $this->studyIn($this->main);
        $this->actingAs($this->recepcion)->postJson(route('studies.flow.defer', $otra), ['reason' => 'Paciente con fiebre'])
            ->assertOk()->assertJsonPath('stage.value', 'diferido');
        $this->assertSame('cita', StudyNote::where('study_id', $otra->id)->value('stage'));
        $otra->update(['status' => StudyStatus::CANCELADO]);
        $this->assertSame(WorkflowStage::CANCELADO, $this->stage($otra));

        $this->assertSame(['citado', 'admitido', 'en_proceso', 'terminado', 'cancelado', 'diferido'],
            array_column(WorkflowStage::options(), 'value'));
    }

    public function test_reglas_de_las_transiciones(): void
    {
        $citado = $this->studyIn($this->main);
        $this->actingAs($this->tecnico)->postJson(route('studies.flow.start', $citado))->assertStatus(422)
            ->assertJsonPath('error', 'Primero se admite al paciente (registro de recepción).');
        $this->actingAs($this->tecnico)->postJson(route('studies.flow.complete', $citado))->assertStatus(422);

        $admitido = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $this->actingAs($this->recepcion)->postJson(route('studies.flow.defer', $admitido), ['reason' => 'x'])->assertStatus(422);

        // La reprogramación de una cita diferida la vuelve a citar.
        $diferido = $this->studyIn($this->main, StudyStatus::AGENDADO, now()->addDay()->setTime(10, 0)->toDateTimeString());
        app(ExamProgress::class)->defer($diferido, 'Sin camilla', $this->recepcion);
        $this->actingAs($this->recepcion)->patch(route('agenda.update', $diferido->id), [
            'study_date' => now()->addDays(3)->setTime(9, 0)->toDateTimeString(),
            'scheduled_end' => now()->addDays(3)->setTime(9, 30)->toDateTimeString(),
        ])->assertSessionHasNoErrors();
        $this->assertSame(WorkflowStage::CITADO, $this->stage($diferido));

        // Otra unidad: no existe para quien no la ve.
        $ajeno = $this->studyIn($this->other, StudyStatus::EN_PROCESO);
        $this->actingAs($this->tecnico)->postJson(route('studies.flow.start', $ajeno))->assertNotFound();
        // El radiólogo ve la lista pero no opera la sala.
        $medico = $this->staff(UserRole::MEDICO, $this->main);
        $this->actingAs($medico)->postJson(route('studies.flow.start', $admitido))->assertForbidden();
    }

    public function test_mpps_inicia_y_termina_sin_bloquear_y_lo_deja_en_bitacora(): void
    {
        $study = $this->studyIn($this->main);
        $progress = app(ExamProgress::class);
        $progress->start($study, null, 'mpps');
        $this->assertSame(WorkflowStage::EN_PROCESO, $this->stage($study));
        $this->assertNotNull($study->fresh()->admitted_at);
        $progress->complete($study->fresh(), null, 'mpps');
        $progress->complete($study->fresh(), null, 'mpps'); // idempotente
        $this->assertSame(WorkflowStage::TERMINADO, $this->stage($study));
        $this->assertSame(1, AuditLog::where('study_id', $study->id)->where('action', 'STUDY_EXAM_COMPLETED')->count());

        $otro = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $progress->start($otro, null, 'mpps');
        $progress->discontinue($otro->fresh(), 'Paciente se movió', null, 'mpps');
        $this->assertSame(WorkflowStage::ADMITIDO, $this->stage($otro));
        $this->assertStringContainsString('interrumpida', StudyNote::where('study_id', $otro->id)->value('body'));
    }

    public function test_en_espera_heredado_se_admite_al_iniciar_por_mpps_o_en_sala(): void
    {
        $progress = app(ExamProgress::class);
        foreach (['mpps', 'ris'] as $source) {
            $study = $this->studyIn($this->main, StudyStatus::EN_ESPERA);
            $progress->start($study, null, $source);
            $study->refresh();
            $this->assertSame(StudyStatus::EN_PROCESO, $study->status, $source);
            $this->assertNotNull($study->admitted_at);
            $this->assertSame(WorkflowStage::EN_PROCESO, WorkflowStage::for($study));
        }
        $directo = $this->studyIn($this->main, StudyStatus::EN_ESPERA);
        $progress->admit($directo);
        $this->assertSame(StudyStatus::EN_PROCESO, $directo->fresh()->status);
    }

    public function test_el_protocolo_guia_el_flujo_consentimiento_y_pasos(): void
    {
        $protocol = StudyProtocol::create([
            'study_type_id' => $this->studyType->id, 'name' => 'RM con contraste', 'requires_contrast' => true,
            'consent_type' => 'contraste', 'consent_text' => 'Autorizo la aplicación de gadolinio.',
            'steps' => ['Retirar objetos metálicos', 'Canalizar vena', 'Secuencias T1 y T2'],
        ]);
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);

        $panel = $this->actingAs($this->tecnico)->getJson(route('studies.flow', $study))->assertOk();
        $panel->assertJsonPath('protocols.0.name', 'RM con contraste')->assertJsonPath('protocols.0.consent_signed', false)
            ->assertJsonPath('missing_consents.0', 'Aplicación de medio de contraste');

        $this->actingAs($this->tecnico)->postJson(route('studies.flow.start', $study))->assertStatus(422)
            ->assertJsonPath('error', 'Falta el consentimiento firmado: Aplicación de medio de contraste.');
        $this->actingAs($this->tecnico)->postJson(route('studies.flow.consent', $study), ['type' => 'contraste', 'witness' => 'Enfermera de turno'])
            ->assertOk()->assertJsonPath('protocols.0.consent_signed', true);
        $this->assertSame('Autorizo la aplicación de gadolinio.', ConsentForm::where('study_id', $study->id)->value('content'));
        $this->actingAs($this->tecnico)->postJson(route('studies.flow.start', $study))->assertOk();

        $this->actingAs($this->tecnico)->postJson(route('studies.flow.complete', $study), ['checks' => [$protocol->id => [0, 2]]])
            ->assertStatus(422)->assertJsonPath('error', 'Faltan pasos del protocolo: RM con contraste: Canalizar vena.');
        $this->actingAs($this->tecnico)->postJson(route('studies.flow.checks', $study), ['checks' => [$protocol->id => [0, 1, 2]]])
            ->assertOk()->assertJsonPath('protocols.0.checked', [0, 1, 2]);
        $this->actingAs($this->tecnico)->postJson(route('studies.flow.complete', $study))->assertOk()
            ->assertJsonPath('stage.value', 'terminado');
    }

    public function test_notas_por_etapa_visibles_sin_sobrescribir_la_de_la_cita(): void
    {
        $this->actingAs($this->recepcion)->post(route('agenda.store'), $this->appointment($this->main, ['notes' => 'Traer estudios previos']));
        $study = Study::firstOrFail();
        $this->actingAs($this->recepcion)->put(route('studies.update', $study->id), [
            'patient_id' => $study->patient_id, 'payer_id' => $study->payer_id, 'study_date' => $study->study_date->toDateTimeString(),
            'study_type_ids' => [$this->studyType->id], 'notes' => 'Traer estudios previos. Llegó sin los previos',
            'technician_id' => null, 'doctor_id' => null, 'radiologist_id' => null,
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->tecnico)->postJson(route('studies.flow.notes', $study), ['stage' => 'observacion', 'body' => 'Náusea leve tras el contraste'])->assertOk();
        $this->actingAs($this->tecnico)->postJson(route('studies.flow.notes', $study), ['stage' => 'ejecucion', 'body' => 'Se repitió la secuencia axial'])->assertOk();

        $notes = $this->actingAs($this->staff(UserRole::MEDICO, $this->main))->getJson(route('studies.flow', $study))->assertOk()->json('notes');
        $this->assertSame(['cita', 'admision', 'observacion', 'ejecucion'], array_column($notes, 'stage'));
        $this->assertSame('Traer estudios previos', $notes[0]['body']);
        $this->assertSame('Llegó sin los previos', ltrim($notes[1]['body'], '. '));
        $this->assertSame('Usuario TECNICO', $notes[2]['author']);
        $this->assertNotNull($notes[2]['at']);
    }

    public function test_paciente_no_identificado_de_urgencias(): void
    {
        $this->actingAs($this->recepcion)->post(route('studies.store'), [
            'unidentified' => true, 'estimated_age' => 35, 'gender' => 'M',
            'branch_id' => $this->main->id, 'payer_id' => $this->payer->id, 'study_type_ids' => [$this->studyType->id],
        ])->assertSessionHasNoErrors();

        $patient = Patient::firstOrFail();
        $this->assertTrue($patient->is_unidentified);
        $this->assertSame('NO IDENTIFICADO', $patient->first_name);
        $this->assertSame("URG-{$patient->id}", $patient->paternal_last_name);
        $this->assertSame(now()->subYears(35)->year, $patient->birth_date->year);
        $study = Study::firstOrFail();
        $this->assertSame('urgente', $study->priority);
        $this->assertSame(WorkflowStage::ADMITIDO, WorkflowStage::for($study));

        $flags = $this->actingAs($this->tecnico)->getJson(route('studies.flow', $study))->json('flags');
        $this->assertEqualsCanonicalizing(['urgente', 'no_identificado'], array_column($flags, 'code'));

        // Sin la casilla, los datos del paciente siguen siendo obligatorios.
        $this->actingAs($this->recepcion)->post(route('studies.store'), [
            'branch_id' => $this->main->id, 'payer_id' => $this->payer->id, 'study_type_ids' => [$this->studyType->id],
        ])->assertSessionHasErrors(['first_name', 'paternal_last_name', 'birth_date']);
        // Con la casilla, la edad estimada es obligatoria.
        $this->actingAs($this->recepcion)->post(route('studies.store'), [
            'unidentified' => true, 'branch_id' => $this->main->id, 'payer_id' => $this->payer->id, 'study_type_ids' => [$this->studyType->id],
        ])->assertSessionHasErrors('estimated_age');
    }

    public function test_el_paciente_no_identificado_se_concilia_con_la_unificacion(): void
    {
        $this->actingAs($this->recepcion)->post(route('studies.store'), [
            'unidentified' => true, 'estimated_age' => 50, 'branch_id' => $this->main->id,
            'payer_id' => $this->payer->id, 'study_type_ids' => [$this->studyType->id],
        ])->assertSessionHasNoErrors();
        $anon = Patient::firstOrFail();
        $real = $this->patient();
        $admin = $this->staff(UserRole::ADMIN, $this->main);

        $this->actingAs($admin)->post(route('patients.merge.store', $real), [
            'candidate_id' => $anon->id, 'keep' => 'current', 'reason' => 'Identificado por su familiar en urgencias',
        ])->assertSessionHasNoErrors();
        $this->assertSame($real->id, Study::firstOrFail()->patient_id);
    }

    public function test_el_tecnico_agrega_procedimientos_sin_quitar_ni_cambiar_lo_cobrado(): void
    {
        $extra = StudyType::create(['modality_id' => $this->modality->id, 'name' => 'RM de columna de prueba', 'active' => true]);
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);

        $this->actingAs($this->tecnico)->postJson(route('studies.flow.services', $study), ['study_type_ids' => [$extra->id]])->assertOk();
        $this->assertEqualsCanonicalizing([$this->studyType->id, $extra->id], $study->studyTypes()->pluck('study_types.id')->all());
        $this->assertSame(1, $study->costs()->where('study_type_id', $extra->id)->count());
        $this->assertSame(1, AuditLog::where('action', 'STUDY_SERVICES_ADDED')->count());

        $this->actingAs($this->tecnico)->postJson(route('studies.flow.services', $study), ['study_type_ids' => [$extra->id]])->assertStatus(422);
        $citado = $this->studyIn($this->main);
        $this->actingAs($this->tecnico)->postJson(route('studies.flow.services', $citado), ['study_type_ids' => [$extra->id]])->assertStatus(422);
    }

    public function test_bandera_de_prioridad_y_alergias(): void
    {
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        \App\Models\PatientAllergy::create(['patient_id' => $study->patient_id, 'substance' => 'Yodo', 'severity' => 'alta']);

        $this->actingAs($this->tecnico)->postJson(route('studies.flow.priority', $study), ['priority' => 'urgente'])->assertOk()
            ->assertJsonPath('priority', 'urgente');
        $flags = $this->actingAs($this->tecnico)->getJson(route('studies.flow', $study))->json('flags');
        $this->assertSame(['urgente', 'alergias'], array_column($flags, 'code'));
        $this->actingAs($this->tecnico)->postJson(route('studies.flow.priority', $study), ['priority' => 'alta'])->assertStatus(422);
    }
}
