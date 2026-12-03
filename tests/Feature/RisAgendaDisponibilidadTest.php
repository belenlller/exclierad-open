<?php

namespace Tests\Feature;

use App\Domain\Workflow\ExamProgress;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AgendaBlock;
use App\Models\BranchHour;
use App\Models\Equipment;
use App\Models\Modality;
use App\Models\Study;
use App\Models\StudyProtocol;
use App\Models\StudyType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Cédula 86, 88, 89, 93 y 95: varias citas en días y horarios distintos desde una ventana, series, salas
 * asociadas a tipos de estudio con su disponibilidad y la siguiente cita disponible por examen y modalidad.
 */
class RisAgendaDisponibilidadTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private User $recepcion;

    private CarbonImmutable $monday;

    private StudyType $tac;

    private Equipment $rm1;

    private Equipment $rm2;

    private Equipment $ct1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $this->monday = CarbonImmutable::now()->next(CarbonImmutable::MONDAY)->setTime(8, 0);
        foreach (range(1, 5) as $d) {
            BranchHour::create(['branch_id' => $this->main->id, 'weekday' => $d, 'opens_at' => '08:00', 'closes_at' => '14:00']);
        }
        $ct = Modality::firstOrCreate(['code' => 'CT'], ['name' => 'Tomografía']);
        $this->tac = StudyType::create(['modality_id' => $ct->id, 'name' => 'TAC de cráneo de prueba', 'active' => true, 'duration_minutes' => 30]);
        $this->studyType->update(['duration_minutes' => 60]);
        $this->rm1 = $this->equipmentIn($this->main, 'RM-1');
        $this->rm2 = $this->equipmentIn($this->main, 'RM-2');
        $this->ct1 = Equipment::create(['branch_id' => $this->main->id, 'modality_id' => $ct->id, 'name' => 'TC-1', 'code' => 'TC-1',
            'capacity' => 1, 'sort_order' => 20, 'active' => true]);
    }

    public function test_salas_por_tipo_de_estudio_con_su_disponibilidad(): void
    {
        $res = $this->actingAs($this->recepcion)->getJson(route('agenda.availability', [
            'branch_id' => $this->main->id, 'study_type_ids' => [$this->tac->id], 'date' => $this->monday->toDateString(),
        ]))->assertOk();
        $this->assertSame(['TC-1'], array_column($res->json('rooms'), 'title'));
        $this->assertSame(30, $res->json('duration_minutes'));
        // 08:00 a 14:00 en pasos de 15 min con 30 min de estudio: 23 huecos.
        $this->assertCount(23, $res->json('rooms.0.slots'));

        // Asociación explícita: RM-2 solo hace la RM de columna; la RM de prueba ya no se ofrece ahí.
        $columna = StudyType::create(['modality_id' => $this->modality->id, 'name' => 'RM de columna de prueba', 'active' => true]);
        $this->rm2->studyTypes()->sync([$columna->id]);
        $rooms = $this->actingAs($this->recepcion)->getJson(route('agenda.availability', [
            'branch_id' => $this->main->id, 'study_type_ids' => [$this->studyType->id], 'date' => $this->monday->toDateString(),
        ]))->json('rooms');
        $this->assertSame(['RM-1'], array_column($rooms, 'title'));

        // La agenda no deja citar en una sala que no hace ese estudio.
        $this->actingAs($this->recepcion)->post(route('agenda.store'), $this->appointment($this->main, [
            'equipment_id' => $this->ct1->id, 'study_date' => $this->monday->setTime(9, 0)->toDateTimeString(),
            'scheduled_end' => $this->monday->setTime(10, 0)->toDateTimeString(),
        ]))->assertSessionHasErrors(['equipment_id' => 'La sala TC-1 no hace: RM de prueba.']);
    }

    public function test_cierre_de_sala_y_ocupacion_quitan_huecos(): void
    {
        AgendaBlock::create(['branch_id' => $this->main->id, 'equipment_id' => $this->ct1->id, 'reason' => 'Mantenimiento',
            'starts_at' => $this->monday->setTime(8, 0), 'ends_at' => $this->monday->setTime(12, 0)]);
        $this->actingAs($this->recepcion)->post(route('agenda.store'), $this->appointment($this->main, [
            'equipment_id' => $this->ct1->id, 'study_type_ids' => [$this->tac->id],
            'study_date' => $this->monday->setTime(12, 0)->toDateTimeString(), 'scheduled_end' => $this->monday->setTime(12, 30)->toDateTimeString(),
        ]))->assertSessionHasNoErrors();

        $slots = $this->actingAs($this->recepcion)->getJson(route('agenda.availability', [
            'branch_id' => $this->main->id, 'study_type_ids' => [$this->tac->id], 'date' => $this->monday->toDateString(),
        ]))->json('rooms.0.slots');
        $this->assertSame($this->monday->setTime(12, 30)->toIso8601String(), $slots[0]['start']);
    }

    public function test_propone_la_siguiente_cita_por_examen_y_modalidad(): void
    {
        // RM-1 ocupada de 8 a 9; RM-2 libre: la siguiente RM es a las 8:00 en RM-2.
        Study::create(['patient_id' => $this->patient()->id, 'branch_id' => $this->main->id, 'payer_id' => $this->payer->id,
            'equipment_id' => $this->rm1->id, 'study_date' => $this->monday, 'scheduled_end' => $this->monday->addHour(),
            'status' => StudyStatus::AGENDADO]);
        $next = $this->actingAs($this->recepcion)->getJson(route('agenda.next', [
            'branch_id' => $this->main->id, 'study_type_ids' => [$this->studyType->id], 'from' => $this->monday->toDateTimeString(),
        ]))->assertOk();
        $next->assertJsonPath('title', 'RM-2')->assertJsonPath('start', $this->monday->toIso8601String());

        // Pidiendo la sala RM-1: a las 9:00.
        $this->actingAs($this->recepcion)->getJson(route('agenda.next', [
            'branch_id' => $this->main->id, 'study_type_ids' => [$this->studyType->id], 'from' => $this->monday->toDateTimeString(),
            'equipment_id' => $this->rm1->id,
        ]))->assertJsonPath('start', $this->monday->setTime(9, 0)->toIso8601String());

        // Viernes 13:45 con un estudio de 60 min: ya no cabe, salta al lunes siguiente.
        $friday = $this->monday->next(CarbonImmutable::FRIDAY)->setTime(13, 45);
        $this->actingAs($this->recepcion)->getJson(route('agenda.next', [
            'branch_id' => $this->main->id, 'study_type_ids' => [$this->studyType->id], 'from' => $friday->toDateTimeString(),
        ]))->assertJsonPath('start', $friday->next(CarbonImmutable::MONDAY)->setTime(8, 0)->toIso8601String());

        // Un examen que ninguna sala hace: 404 con mensaje.
        $rx = StudyType::create(['modality_id' => Modality::firstOrCreate(['code' => 'DX'], ['name' => 'Rayos X'])->id, 'name' => 'Tórax', 'active' => true]);
        $this->actingAs($this->recepcion)->getJson(route('agenda.next', ['branch_id' => $this->main->id, 'study_type_ids' => [$rx->id]]))
            ->assertNotFound()->assertJsonPath('error', 'No hay sala libre para ese estudio en los próximos 60 días.');
    }

    public function test_varias_citas_en_dias_y_horarios_distintos_desde_una_ventana(): void
    {
        $patient = $this->patient();
        $res = $this->actingAs($this->recepcion)->postJson(route('agenda.batch'), [
            'patient_id' => $patient->id, 'branch_id' => $this->main->id, 'payer_id' => $this->payer->id, 'notes' => 'Traer orden médica',
            'appointments' => [
                ['study_type_ids' => [$this->studyType->id], 'study_date' => $this->monday->setTime(9, 0)->toDateTimeString(), 'equipment_id' => $this->rm1->id],
                ['study_type_ids' => [$this->tac->id], 'study_date' => $this->monday->addDays(2)->setTime(11, 0)->toDateTimeString(), 'auto_room' => true],
            ],
        ])->assertCreated();

        $this->assertCount(2, $res->json('created'));
        $studies = Study::orderBy('study_date')->get();
        $this->assertSame([$this->rm1->id, $this->ct1->id], $studies->pluck('equipment_id')->all());
        $this->assertSame([60, 30], $studies->map(fn ($s) => (int) $s->study_date->diffInMinutes($s->scheduled_end))->all());
        $this->assertCount(1, $studies->pluck('appointment_group')->unique());
        $this->assertSame([1, 2], $studies->pluck('group_index')->all());
        $this->assertTrue($studies->every(fn ($s) => $s->status === StudyStatus::AGENDADO && $s->costs()->count() === 1));
        $this->assertSame(2, \App\Models\StudyNote::where('stage', 'cita')->count());
    }

    public function test_todo_o_nada_si_una_cita_no_cabe(): void
    {
        $this->actingAs($this->recepcion)->postJson(route('agenda.batch'), [
            'patient_id' => $this->patient()->id, 'branch_id' => $this->main->id,
            'appointments' => [
                ['study_type_ids' => [$this->studyType->id], 'study_date' => $this->monday->setTime(9, 0)->toDateTimeString(), 'equipment_id' => $this->rm1->id],
                ['study_type_ids' => [$this->studyType->id], 'study_date' => $this->monday->setTime(13, 30)->toDateTimeString(), 'equipment_id' => $this->rm1->id],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors('appointments.1.study_date');
        $this->assertSame(0, Study::count());

        // Sala que no hace el estudio.
        $this->actingAs($this->recepcion)->postJson(route('agenda.batch'), [
            'patient_id' => $this->patient()->id, 'branch_id' => $this->main->id,
            'appointments' => [['study_type_ids' => [$this->tac->id], 'study_date' => $this->monday->setTime(9, 0)->toDateTimeString(), 'equipment_id' => $this->rm1->id]],
        ])->assertStatus(422)->assertJsonValidationErrors('appointments.0.equipment_id');

        // Otra unidad: no.
        $this->actingAs($this->recepcion)->postJson(route('agenda.batch'), [
            'patient_id' => $this->patient()->id, 'branch_id' => $this->other->id,
            'appointments' => [['study_type_ids' => [$this->studyType->id], 'study_date' => $this->monday->setTime(9, 0)->toDateTimeString()]],
        ])->assertForbidden();
    }

    public function test_programacion_de_series(): void
    {
        $this->actingAs($this->recepcion)->postJson(route('agenda.batch'), [
            'patient_id' => $this->patient()->id, 'branch_id' => $this->main->id,
            'appointments' => [['study_type_ids' => [$this->tac->id], 'study_date' => $this->monday->setTime(10, 0)->toDateTimeString(), 'auto_room' => true]],
            'series' => ['every_days' => 7, 'count' => 4],
        ])->assertCreated()->assertJsonCount(4, 'created');

        $dates = Study::orderBy('study_date')->pluck('study_date')->map->toDateTimeString()->all();
        $this->assertSame([0, 7, 14, 21], array_map(fn ($d) => (int) $this->monday->setTime(10, 0)->diffInDays(CarbonImmutable::parse($d)), $dates));
        $this->assertTrue(Study::all()->every(fn ($s) => $s->equipment_id === $this->ct1->id));
    }

    public function test_las_citas_diferidas_liberan_su_horario_y_se_listan_para_reprogramar(): void
    {
        $this->actingAs($this->recepcion)->post(route('agenda.store'), $this->appointment($this->main, [
            'equipment_id' => $this->ct1->id, 'study_type_ids' => [$this->tac->id],
            'study_date' => $this->monday->setTime(9, 0)->toDateTimeString(), 'scheduled_end' => $this->monday->setTime(9, 30)->toDateTimeString(),
        ]))->assertSessionHasNoErrors();
        $study = Study::firstOrFail();
        app(ExamProgress::class)->defer($study, 'Equipo descompuesto', $this->recepcion);

        $events = $this->actingAs($this->recepcion)->getJson(route('agenda.events', [
            'start' => $this->monday->toDateString(), 'end' => $this->monday->toDateString(),
        ]))->json();
        $this->assertNotContains($study->id, array_column($events, 'id'));
        $this->actingAs($this->recepcion)->getJson(route('agenda.deferred'))->assertOk()
            ->assertJsonPath('0.id', $study->id)->assertJsonPath('0.reason', 'Equipo descompuesto');
        // El hueco quedó libre.
        $this->actingAs($this->recepcion)->post(route('agenda.store'), $this->appointment($this->main, [
            'equipment_id' => $this->ct1->id, 'study_type_ids' => [$this->tac->id],
            'study_date' => $this->monday->setTime(9, 0)->toDateTimeString(), 'scheduled_end' => $this->monday->setTime(9, 30)->toDateTimeString(),
        ]))->assertSessionHasNoErrors();
    }

    public function test_catalogo_de_protocolos_y_salas(): void
    {
        $admin = $this->staff(UserRole::ADMIN, $this->main);
        $this->actingAs($admin)->get(route('catalogs.ris'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('CatalogosRis')->where('canRooms', true)->has('rooms', 3));

        $this->actingAs($admin)->post(route('catalogs.ris.protocols.store'), [
            'study_type_id' => $this->tac->id, 'name' => 'TAC simple', 'requires_contrast' => false, 'active' => true,
            'steps' => ['Verificar identidad', '', 'Retirar objetos metálicos'], 'label_copies' => 3,
        ])->assertSessionHasNoErrors();
        $protocol = StudyProtocol::firstOrFail();
        $this->assertSame(['Verificar identidad', 'Retirar objetos metálicos'], $protocol->steps);
        $this->actingAs($admin)->post(route('catalogs.ris.protocols.store'), ['study_type_id' => $this->tac->id, 'name' => 'Otro'])
            ->assertSessionHasErrors('study_type_id');
        $this->actingAs($admin)->put(route('catalogs.ris.protocols.update', $protocol), [
            'study_type_id' => $this->tac->id, 'name' => 'TAC simple de cráneo', 'active' => false,
        ])->assertSessionHasNoErrors();
        $this->assertFalse($protocol->fresh()->active);

        $this->actingAs($admin)->put(route('catalogs.ris.rooms', $this->rm2), ['study_type_ids' => [$this->studyType->id]])->assertSessionHasNoErrors();
        $this->assertSame([$this->studyType->id], $this->rm2->studyTypes()->pluck('study_types.id')->all());

        // Recepción no administra catálogos.
        $this->actingAs($this->recepcion)->get(route('catalogs.ris'))->assertForbidden();
    }

    public function test_etiqueta_de_admision_y_consentimiento_por_tipo_de_estudio(): void
    {
        StudyProtocol::create(['study_type_id' => $this->studyType->id, 'name' => 'RM con contraste', 'requires_contrast' => true,
            'consent_type' => 'contraste', 'consent_text' => 'Autorizo la aplicación de gadolinio.', 'label_copies' => 2]);
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);

        $label = $this->actingAs($this->recepcion)->get(route('studies.admission.label', $study))->assertOk();
        $this->assertSame('application/pdf', $label->headers->get('Content-Type'));
        $consent = $this->actingAs($this->recepcion)->get(route('studies.admission.consent', [$study, 'contraste']))->assertOk();
        $this->assertSame('application/pdf', $consent->headers->get('Content-Type'));
        // Sin protocolo que lo pida, no hay consentimiento de ese tipo.
        $this->actingAs($this->recepcion)->get(route('studies.admission.consent', [$study, 'resonancia']))->assertNotFound();
        $this->assertSame(2, \App\Models\AuditLog::where('action', 'STUDY_LABEL_PRINT')->count());

        $ajeno = $this->studyIn($this->other, StudyStatus::EN_PROCESO);
        $this->actingAs($this->recepcion)->get(route('studies.admission.label', $ajeno))->assertForbidden();
    }
}
