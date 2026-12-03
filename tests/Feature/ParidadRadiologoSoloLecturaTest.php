<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\StudyCost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Paridad por nivel, punto 7 (PA-13): el médico radiólogo ve la Lista de trabajo y la Agenda en solo
 * lectura y sin dinero (la lista le oculta el total).
 * Todo ficticio.
 */
class ParidadRadiologoSoloLecturaTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    public function test_el_radiologo_ve_la_lista_sin_dinero_y_sin_capacidades_de_escritura(): void
    {
        $medico = $this->staff(UserRole::MEDICO, $this->main);
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        StudyCost::create(['study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'price' => 1500,
            'doctor_fee' => 300, 'technician_fee' => 100, 'material_cost' => 0]);

        $this->actingAs($medico)->get('/main')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Worklist')
                ->where('showMoney', false)
                ->where('studies.0.id', $study->id)
                ->has('studies.0.payments', 0)
                ->where('kpis.today_collection', null)
                ->where('auth.caps', fn ($caps) => $caps['menu.worklist']['ver'] && ! $caps['menu.worklist']['crear']
                    && ! $caps['menu.worklist']['editar'] && ! $caps['menu.worklist']['eliminar']
                    && $caps['menu.agenda']['ver'] && ! $caps['menu.agenda']['crear'] && ! $caps['menu.agenda']['editar'])
                ->where('auth.can.entregar_resultados', false));
    }

    public function test_el_radiologo_no_registra_guarda_ni_entrega(): void
    {
        $medico = $this->staff(UserRole::MEDICO, $this->main);
        $study = $this->studyIn($this->main, StudyStatus::AGENDADO);

        $this->actingAs($medico)->post(route('studies.store'), [])->assertForbidden();
        $this->actingAs($medico)->put(route('studies.update', $study->id), [])->assertForbidden();
        $this->actingAs($medico)->post(route('studies.deliver', $study->id), ['delivered_to' => 'X'])->assertForbidden();
        $this->actingAs($medico)->get(route('studies.result-link', $study->id))->assertForbidden();
        $this->assertSame(StudyStatus::AGENDADO, $study->fresh()->status);
    }

    public function test_el_radiologo_consulta_la_agenda_pero_no_agenda_ni_reserva(): void
    {
        $medico = $this->staff(UserRole::MEDICO, $this->main);
        $study = $this->studyIn($this->main, StudyStatus::AGENDADO, now()->addDay()->setTime(10, 0)->toDateTimeString());

        $this->actingAs($medico)->get(route('agenda.index'))->assertOk();
        $events = $this->actingAs($medico)->getJson(route('agenda.events', [
            'start' => now()->toDateString(), 'end' => now()->addDays(2)->toDateString(),
        ]))->assertOk()->json();
        $this->assertFalse(collect($events)->firstWhere('id', $study->id)['editable']);

        $this->actingAs($medico)->post(route('agenda.store'), $this->appointment($this->main))->assertForbidden();
        $this->actingAs($medico)->post(route('agenda.blocks.store'), [])->assertForbidden();
        $this->actingAs($medico)->post(route('patients.quick'), [])->assertForbidden();
        $this->actingAs($medico)->patch(route('agenda.update', $study->id), [])->assertForbidden();
    }

    public function test_una_plantilla_de_rol_no_le_abre_la_escritura(): void
    {
        $medico = $this->staff(UserRole::MEDICO, $this->main);
        \App\Models\RoleViewSetting::create(['role' => UserRole::MEDICO->value, 'view_key' => 'menu.worklist', 'capability' => 'crear', 'enabled' => true]);

        $this->assertFalse(\App\Support\ViewAccess::allowsCap($medico, 'menu.worklist', 'crear'));
    }
}
