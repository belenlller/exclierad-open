<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\Study;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Paridad por nivel, punto 6 (PA-03): la agenda edita, mueve (arrastrar), redimensiona y borra citas
 * Agendadas, como en el viejo (calendario editable para Recepción y Admin). Borrar = la cita queda
 * Cancelada con motivo y bitácora; no se elimina el registro. Todo ficticio.
 */
class ParidadAgendaEditableTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private function cita(): Study
    {
        $study = $this->studyIn($this->main, StudyStatus::AGENDADO, now()->addDay()->setTime(10, 0)->toDateTimeString());
        $study->update(['scheduled_end' => now()->addDay()->setTime(10, 30)]);

        return $study->fresh();
    }

    private function mover(Study $study, int $hour, array $extra = []): array
    {
        return array_merge([
            'study_date' => now()->addDay()->setTime($hour, 0)->format('Y-m-d H:i'),
            'scheduled_end' => now()->addDay()->setTime($hour, 45)->format('Y-m-d H:i'),
        ], $extra);
    }

    public function test_recepcion_mueve_y_redimensiona_una_cita_agendada(): void
    {
        $study = $this->cita();
        $equipo = $this->equipmentIn($this->main, 'RM-2');

        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main))
            ->patch(route('agenda.update', $study->id), $this->mover($study, 12, ['equipment_id' => $equipo->id]))
            ->assertSessionHasNoErrors();

        $study->refresh();
        $this->assertSame('12:00', $study->study_date->format('H:i'));
        $this->assertSame('12:45', $study->scheduled_end->format('H:i'));
        $this->assertSame($equipo->id, (int) $study->equipment_id);
        $this->assertSame(StudyStatus::AGENDADO, $study->status);
        $this->assertSame(1, AuditLog::where('action', 'AGENDA_APPOINTMENT_UPDATE')->count());
    }

    public function test_el_tecnico_y_el_capturista_no_editan_citas(): void
    {
        $study = $this->cita();
        foreach ([UserRole::TECNICO, UserRole::CAPTURISTA] as $role) {
            $this->actingAs($this->staff($role, $this->main))
                ->patch(route('agenda.update', $study->id), $this->mover($study, 12))->assertForbidden();
            $this->actingAs($this->staff($role, $this->main))
                ->delete(route('agenda.destroy', $study->id))->assertForbidden();
        }
        $this->assertSame('10:00', $study->fresh()->study_date->format('H:i'));
    }

    public function test_no_se_mueve_lo_registrado_ni_lo_cobrado(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $registrado = $this->studyIn($this->main, StudyStatus::EN_PROCESO, now()->addDay()->setTime(9, 0)->toDateTimeString());
        $this->actingAs($recepcion)->patch(route('agenda.update', $registrado->id), $this->mover($registrado, 12))
            ->assertSessionHasErrors('error');

        $cobrada = $this->cita();
        $payment = Payment::create(['branch_id' => $this->main->id, 'collected_by' => $recepcion->id, 'payment_method' => 'efectivo', 'subtotal' => 1, 'tax' => 0, 'total' => 1]);
        $payment->studies()->attach($cobrada->id);
        $this->actingAs($recepcion)->delete(route('agenda.destroy', $cobrada->id))->assertSessionHasErrors('error');
        $this->assertSame(StudyStatus::AGENDADO, $cobrada->fresh()->status);

        // El Administrador sí mueve una cita cobrada.
        $this->actingAs($this->staff(UserRole::ADMIN, null))->patch(route('agenda.update', $cobrada->id), $this->mover($cobrada, 13))
            ->assertSessionHasNoErrors();
        $this->assertSame('13:00', $cobrada->fresh()->study_date->format('H:i'));
    }

    public function test_al_mover_se_respetan_capacidad_y_duracion_minima(): void
    {
        $equipo = $this->equipmentIn($this->main);
        $otra = $this->cita();
        $otra->update(['equipment_id' => $equipo->id, 'study_date' => now()->addDay()->setTime(12, 0), 'scheduled_end' => now()->addDay()->setTime(12, 30)]);
        $study = $this->cita();
        $study->update(['equipment_id' => $equipo->id]);
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);

        // Moverse sobre sí misma (redimensionar) no choca consigo.
        $this->actingAs($recepcion)->patch(route('agenda.update', $study->id), [
            'study_date' => now()->addDay()->setTime(10, 0)->format('Y-m-d H:i'),
            'scheduled_end' => now()->addDay()->setTime(11, 0)->format('Y-m-d H:i'),
        ])->assertSessionHasNoErrors();
        // Sobre la otra cita del mismo equipo: lleno.
        $this->actingAs($recepcion)->patch(route('agenda.update', $study->id), $this->mover($study, 12))
            ->assertSessionHasErrors('equipment_id');
        // Menos de 15 minutos.
        $this->actingAs($recepcion)->patch(route('agenda.update', $study->id), [
            'study_date' => now()->addDay()->setTime(15, 0)->format('Y-m-d H:i'),
            'scheduled_end' => now()->addDay()->setTime(15, 10)->format('Y-m-d H:i'),
        ])->assertSessionHasErrors('scheduled_end');
    }

    public function test_borrar_una_cita_la_cancela_con_motivo_y_libera_la_agenda(): void
    {
        $study = $this->cita();
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);

        $this->actingAs($recepcion)->delete(route('agenda.destroy', $study->id), ['reason' => 'Llamó para cancelar'])
            ->assertSessionHasNoErrors();

        $study->refresh();
        $this->assertSame(StudyStatus::CANCELADO, $study->status);
        $this->assertStringContainsString('Llamó para cancelar', $study->cancel_reason);
        $this->assertSame(1, AuditLog::where('action', 'AGENDA_APPOINTMENT_DELETE')->count());

        $events = $this->actingAs($recepcion)->getJson(route('agenda.events', [
            'start' => now()->toDateString(), 'end' => now()->addDays(2)->toDateString(),
        ]))->assertOk()->json();
        $this->assertNotContains($study->id, collect($events)->pluck('id')->all());
    }

    public function test_los_eventos_dicen_si_se_pueden_arrastrar(): void
    {
        $study = $this->cita();
        $range = ['start' => now()->toDateString(), 'end' => now()->addDays(2)->toDateString()];

        $ev = fn ($user) => collect($this->actingAs($user)->getJson(route('agenda.events', $range))->json())->firstWhere('id', $study->id);
        $this->assertTrue($ev($this->staff(UserRole::RECEPCION, $this->main))['editable']);
        $this->assertFalse($ev($this->staff(UserRole::TECNICO, $this->main))['editable']);
    }
}
