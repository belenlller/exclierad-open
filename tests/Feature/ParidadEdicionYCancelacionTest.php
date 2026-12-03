<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Payment;
use App\Models\Study;
use App\Models\StudyType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Paridad por nivel, punto 4 (PA-06 y PA-07, decisión de producto, 2026-10-24): fuera del Administrador,
 * Guardar solo modifica lo «Agendado», y solo el Administrador cancela estudios.
 * Todo ficticio.
 */
class ParidadEdicionYCancelacionTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    /** Datos del estudio tal como están (lo que mandaría el panel sin cambios). */
    private function payload(Study $study, array $overrides = []): array
    {
        return array_merge([
            'patient_id' => $study->patient_id,
            'payer_id' => $study->payer_id,
            'doctor_id' => $study->doctor_id,
            'technician_id' => $study->technician_id,
            'radiologist_id' => $study->radiologist_id,
            'study_date' => $study->study_date->format('Y-m-d H:i'),
            'study_type_ids' => $study->studyTypes()->pluck('study_types.id')->all(),
            'notes' => $study->notes,
        ], $overrides);
    }

    private function pay(Study $study, ?\App\Models\User $by = null): Payment
    {
        $payment = Payment::create([
            'branch_id' => $study->branch_id, 'collected_by' => $by?->id, 'payment_method' => 'efectivo',
            'subtotal' => 100, 'tax' => 0, 'total' => 100,
        ]);
        $payment->studies()->attach($study->id);

        return $payment;
    }

    public function test_solo_el_admin_tiene_los_permisos_de_cancelar_y_editar_lo_registrado(): void
    {
        foreach ([UserRole::ADMINISTRATIVO, UserRole::RECEPCION, UserRole::TECNICO, UserRole::MEDICO] as $role) {
            $u = $this->staff($role, $this->main);
            $this->assertFalse(Gate::forUser($u)->allows('cancelar-estudio'), "{$role->name} no cancela");
            $this->assertFalse(Gate::forUser($u)->allows('editar-estudio-registrado'), "{$role->name} no edita lo registrado");
        }
        $admin = $this->staff(UserRole::ADMIN, null);
        $this->assertTrue(Gate::forUser($admin)->allows('cancelar-estudio'));
        $this->assertTrue(Gate::forUser($admin)->allows('editar-estudio-registrado'));
    }

    public function test_recepcion_no_cancela_un_estudio_y_el_admin_si(): void
    {
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);

        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main))
            ->post(route('studies.cancel', $study), ['cancel_reason' => 'Prueba'])->assertForbidden();
        $this->assertSame(StudyStatus::EN_PROCESO, $study->fresh()->status);

        $this->actingAs($this->staff(UserRole::ADMIN, null))
            ->post(route('studies.cancel', $study), ['cancel_reason' => 'Prueba'])->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::CANCELADO, $study->fresh()->status);
    }

    public function test_recepcion_edita_libremente_una_cita_agendada_sin_cobro(): void
    {
        $study = $this->studyIn($this->main, StudyStatus::AGENDADO);
        $otro = StudyType::create(['modality_id' => $this->modality->id, 'name' => 'RM extra', 'active' => true]);

        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main))
            ->put(route('studies.update', $study->id), $this->payload($study, [
                'study_type_ids' => [$this->studyType->id, $otro->id], 'notes' => 'Cambio en mostrador',
            ]))->assertSessionHasNoErrors();

        $study->refresh();
        $this->assertSame('Cambio en mostrador', $study->notes);
        $this->assertCount(2, $study->studyTypes);
        $this->assertSame(StudyStatus::EN_PROCESO, $study->status);
    }

    public function test_recepcion_no_cambia_servicios_ni_notas_de_un_estudio_registrado(): void
    {
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $otro = StudyType::create(['modality_id' => $this->modality->id, 'name' => 'RM extra', 'active' => true]);

        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main))
            ->put(route('studies.update', $study->id), $this->payload($study, [
                'study_type_ids' => [$otro->id], 'notes' => 'Intento',
            ]))->assertSessionHasErrors('error');

        $study->refresh();
        $this->assertNull($study->notes);
        $this->assertSame([$this->studyType->id], $study->studyTypes->pluck('id')->all());
    }

    public function test_con_cobro_vigente_recepcion_solo_cambia_las_asignaciones(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);
        $study = $this->studyIn($this->main, StudyStatus::AGENDADO);
        $this->pay($study, $recepcion);

        // Cambiar la fecha de una cita ya cobrada: rechazado.
        $this->actingAs($recepcion)->put(route('studies.update', $study->id), $this->payload($study, [
            'study_date' => now()->addDays(3)->setTime(9, 0)->format('Y-m-d H:i'),
        ]))->assertSessionHasErrors('error');

        // Confirmar la llegada y asignar al técnico: permitido.
        $this->actingAs($recepcion)->put(route('studies.update', $study->id), $this->payload($study, [
            'technician_id' => $tecnico->id,
        ]))->assertSessionHasNoErrors();
        $this->assertSame($tecnico->id, (int) $study->fresh()->technician_id);

        // El Administrador sí cambia lo registrado.
        $this->actingAs($this->staff(UserRole::ADMIN, null))->put(route('studies.update', $study->id), $this->payload($study->fresh(), [
            'notes' => 'Corrección del Administrador',
        ]))->assertSessionHasNoErrors();
        $this->assertSame('Corrección del Administrador', $study->fresh()->notes);
    }

    public function test_la_lista_marca_lo_bloqueado_y_comparte_los_permisos(): void
    {
        $agendado = $this->studyIn($this->main, StudyStatus::AGENDADO);
        $registrado = $this->studyIn($this->main, StudyStatus::EN_PROCESO, now()->setTime(11, 0));

        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main))->get('/main')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Worklist')
                ->where('studies', fn ($studies) => collect($studies)->firstWhere('id', $agendado->id)['reception_locked'] === false
                    && collect($studies)->firstWhere('id', $registrado->id)['reception_locked'] === true)
                ->where('auth.can.editar_estudio_registrado', false)
                ->where('auth.can.cancelar_estudio', false));
    }
}
