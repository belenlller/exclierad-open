<?php

namespace Tests\Feature;

use App\Domain\Workflow\ExamProgress;
use App\Enums\UserRole;
use App\Models\AgendaBlock;
use App\Models\AgendaHoliday;
use App\Models\AuditLog;
use App\Models\Modality;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\TestConflictRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Matriz 2, renglones 45, 52, 54 y 55: reglas de conflicto entre pruebas y por paciente, días festivos,
 * bloqueos por modalidad y asignar fecha a una solicitud soltándola en la agenda.
 */
class Matriz2AgendaReglasTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private User $recepcion;

    private User $admin;

    private StudyType $tac;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $this->admin = $this->staff(UserRole::ADMIN, null);
        $ct = Modality::firstOrCreate(['code' => 'CT'], ['name' => 'Tomografía']);
        $this->tac = StudyType::create(['modality_id' => $ct->id, 'name' => 'TAC con contraste de prueba', 'active' => true]);
    }

    private function book(array $overrides = [])
    {
        return $this->actingAs($this->recepcion)->post(route('agenda.store'), $this->appointment($this->main, $overrides));
    }

    public function test_exclusion_e_intervalos_entre_pruebas(): void
    {
        $patient = $this->patient();
        $day = now()->addDays(3)->setTime(10, 0);
        $this->actingAs($this->admin)->post('/agenda/reglas/conflictos', [
            'type' => 'exclusion', 'study_type_id' => $this->studyType->id, 'other_study_type_id' => $this->tac->id, 'hours' => 48,
        ])->assertSessionHasNoErrors();
        $this->assertTrue(AuditLog::where('action', 'AGENDA_CONFLICT_RULE_CREATED')->exists());

        $this->book(['patient_id' => $patient->id, 'study_date' => $day->toDateTimeString(), 'scheduled_end' => $day->copy()->addMinutes(30)->toDateTimeString()])
            ->assertSessionHasNoErrors();
        // La TAC al día siguiente choca (menos de 48 h).
        $next = $day->copy()->addDay();
        $this->book(['patient_id' => $patient->id, 'study_type_ids' => [$this->tac->id], 'study_date' => $next->toDateTimeString(), 'scheduled_end' => $next->copy()->addMinutes(30)->toDateTimeString()])
            ->assertSessionHasErrors('study_type_ids');
        // A los tres días, no.
        $later = $day->copy()->addDays(3);
        $this->book(['patient_id' => $patient->id, 'study_type_ids' => [$this->tac->id], 'study_date' => $later->toDateTimeString(), 'scheduled_end' => $later->copy()->addMinutes(30)->toDateTimeString()])
            ->assertSessionHasNoErrors();
        // Otro paciente no se ve afectado.
        $this->book(['study_type_ids' => [$this->tac->id], 'study_date' => $next->toDateTimeString(), 'scheduled_end' => $next->copy()->addMinutes(30)->toDateTimeString()])
            ->assertSessionHasNoErrors();

        // Intervalo máximo: la TAC solo dentro de 72 h después de la RM.
        TestConflictRule::query()->update(['active' => false]);
        TestConflictRule::create(['type' => 'max_interval', 'study_type_id' => $this->studyType->id, 'other_study_type_id' => $this->tac->id, 'hours' => 72, 'active' => true]);
        $p2 = $this->patient();
        $far = $day->copy()->addDays(10);
        $this->book(['patient_id' => $p2->id, 'study_type_ids' => [$this->tac->id], 'study_date' => $far->toDateTimeString(), 'scheduled_end' => $far->copy()->addMinutes(30)->toDateTimeString()])
            ->assertSessionHasErrors('study_type_ids');
        $this->book(['patient_id' => $p2->id, 'study_date' => $far->copy()->subDays(2)->toDateTimeString(), 'scheduled_end' => $far->copy()->subDays(2)->addMinutes(30)->toDateTimeString()])
            ->assertSessionHasNoErrors();
        $this->book(['patient_id' => $p2->id, 'study_type_ids' => [$this->tac->id], 'study_date' => $far->toDateTimeString(), 'scheduled_end' => $far->copy()->addMinutes(30)->toDateTimeString()])
            ->assertSessionHasNoErrors();
    }

    public function test_restriccion_por_paciente_y_al_mover_la_cita(): void
    {
        TestConflictRule::create(['type' => 'patient', 'study_type_id' => $this->tac->id, 'allowed_gender' => 'F', 'min_age' => 18, 'active' => true]);
        $man = $this->patient();
        $man->update(['gender' => 'M']);
        $woman = $this->patient();
        $woman->update(['gender' => 'Femenino']);
        $at = now()->addDays(2)->setTime(9, 0);
        $slot = ['study_type_ids' => [$this->tac->id], 'study_date' => $at->toDateTimeString(), 'scheduled_end' => $at->copy()->addMinutes(30)->toDateTimeString()];
        $this->book(['patient_id' => $man->id] + $slot)->assertSessionHasErrors('study_type_ids');
        $this->book(['patient_id' => $woman->id] + $slot)->assertSessionHasNoErrors();

        // Mover una cita también revisa las reglas.
        TestConflictRule::create(['type' => 'min_interval', 'study_type_id' => $this->studyType->id, 'other_study_type_id' => $this->tac->id, 'hours' => 24, 'active' => true]);
        $rm = $this->studyIn($this->main, at: $at->copy()->addDays(5)->toDateTimeString());
        $rm->update(['patient_id' => $woman->id]);
        $this->actingAs($this->recepcion)->patch("/agenda/appointments/{$rm->id}", [
            'study_date' => $at->copy()->addHours(2)->toDateTimeString(), 'scheduled_end' => $at->copy()->addHours(2)->addMinutes(30)->toDateTimeString(),
        ])->assertSessionHasErrors('study_date');
    }

    public function test_dias_festivos_y_bloqueo_por_modalidad(): void
    {
        $holiday = now()->addDays(4)->setTime(10, 0);
        $this->actingAs($this->recepcion)->post('/agenda/reglas/festivos', ['date' => $holiday->toDateString(), 'name' => 'Festivo de prueba'])->assertForbidden();
        $this->actingAs($this->admin)->post('/agenda/reglas/festivos', ['date' => $holiday->toDateString(), 'name' => 'Festivo de prueba'])->assertSessionHasNoErrors();
        $this->book(['study_date' => $holiday->toDateTimeString(), 'scheduled_end' => $holiday->copy()->addMinutes(30)->toDateTimeString()])
            ->assertSessionHasErrors('study_date');
        // Festivo de otra unidad: aquí sí se agenda.
        AgendaHoliday::query()->update(['branch_id' => $this->other->id]);
        $this->book(['study_date' => $holiday->toDateTimeString(), 'scheduled_end' => $holiday->copy()->addMinutes(30)->toDateTimeString()])
            ->assertSessionHasNoErrors();

        // Bloqueo de la modalidad RM: los equipos RM no reciben citas; otra modalidad sí.
        $rm1 = $this->equipmentIn($this->main, 'RM-1');
        $at = now()->addDays(6)->setTime(11, 0);
        $this->actingAs($this->recepcion)->post('/agenda/reglas/bloqueos-modalidad', [
            'branch_id' => $this->main->id, 'modality_id' => $this->modality->id, 'starts_at' => $at->copy()->subHour()->toDateTimeString(),
            'ends_at' => $at->copy()->addHours(3)->toDateTimeString(), 'reason' => 'Resonador en reparación',
        ])->assertSessionHasNoErrors();
        $this->assertSame($this->modality->id, AgendaBlock::first()->modality_id);
        $this->book(['equipment_id' => $rm1->id, 'study_date' => $at->toDateTimeString(), 'scheduled_end' => $at->copy()->addMinutes(30)->toDateTimeString()])
            ->assertSessionHasErrors('study_date');
        $this->book(['study_type_ids' => [$this->tac->id], 'study_date' => $at->toDateTimeString(), 'scheduled_end' => $at->copy()->addMinutes(30)->toDateTimeString()])
            ->assertSessionHasNoErrors();
        // El médico no bloquea modalidades.
        $this->actingAs($this->staff(UserRole::MEDICO, null))->post('/agenda/reglas/bloqueos-modalidad', [
            'branch_id' => $this->main->id, 'modality_id' => $this->modality->id, 'starts_at' => $at->toDateTimeString(),
            'ends_at' => $at->copy()->addHour()->toDateTimeString(), 'reason' => 'x',
        ])->assertForbidden();

        $this->actingAs($this->recepcion)->get('/agenda/reglas')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Matriz2/ReglasAgenda')->where('can.rules', false)->where('can.blocks', true)->has('modalityBlocks', 1));
    }

    public function test_solicitud_sin_cita_se_suelta_en_la_agenda(): void
    {
        $study = $this->studyIn($this->main, at: now()->addDay()->setTime(9, 0)->toDateTimeString());
        app(ExamProgress::class)->defer($study, 'Sin fecha', $this->recepcion);
        $pending = $this->actingAs($this->recepcion)->getJson('/agenda/diferidas')->assertOk()->json();
        $this->assertSame($study->id, $pending[0]['id']);
        $this->assertSame(30, $pending[0]['minutes']);

        // Soltarla en la agenda manda el mismo PATCH que arrastrar una cita: queda citada a esa hora.
        $at = now()->addDays(2)->setTime(12, 0);
        $this->actingAs($this->recepcion)->patch("/agenda/appointments/{$study->id}", [
            'study_date' => $at->toDateTimeString(), 'scheduled_end' => $at->copy()->addMinutes(30)->toDateTimeString(),
        ])->assertSessionHasNoErrors();
        $study = $study->fresh();
        $this->assertNull($study->deferred_at);
        $this->assertSame($at->format('Y-m-d H:i'), $study->study_date->format('Y-m-d H:i'));
        $this->assertSame('citado', \App\Enums\TestState::for($study)->value);
    }
}
