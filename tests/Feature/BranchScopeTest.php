<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AgendaBlock;
use App\Models\Study;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Aislamiento por unidad en agenda, lista de trabajo y reportes (huecos H-1 a H-8 de
 * diseño de sucursales). Con una sola unidad no se notaban; con la segunda,
 * el personal de una sede no debe ver ni operar en la otra. Quien ve todas sí.
 */
class BranchScopeTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    // ── Agenda ───────────────────────────────────────────────────────────────

    public function test_recepcion_no_agenda_en_otra_unidad(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);

        $this->actingAs($recepcion)->post(route('agenda.store'), $this->appointment($this->other))->assertForbidden();
        $this->assertSame(0, Study::count());

        $this->actingAs($recepcion)->post(route('agenda.store'), $this->appointment($this->main))->assertSessionHasNoErrors();
        $this->assertSame($this->main->id, Study::sole()->branch_id);
    }

    public function test_el_equipo_tiene_que_ser_de_la_unidad_de_la_cita(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $ajeno = $this->equipmentIn($this->other);

        $this->actingAs($recepcion)
            ->post(route('agenda.store'), $this->appointment($this->main, ['equipment_id' => $ajeno->id]))
            ->assertSessionHasErrors('equipment_id');
        $this->assertSame(0, Study::count());
    }

    public function test_recepcion_no_bloquea_ni_borra_bloqueos_de_otra_unidad(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $admin = $this->staff(UserRole::ADMINISTRATIVO, $this->main);
        $block = ['branch_id' => $this->other->id, 'starts_at' => now()->addDay()->setTime(9, 0)->toDateTimeString(),
            'ends_at' => now()->addDay()->setTime(10, 0)->toDateTimeString(), 'reason' => 'Mantenimiento'];

        $this->actingAs($recepcion)->post(route('agenda.blocks.store'), $block)->assertForbidden();
        $this->assertSame(0, AgendaBlock::count());

        // Un bloqueo de la otra unidad no existe para el administrativo de la principal (borrar exige `eliminar`).
        $ajeno = AgendaBlock::create([...$block, 'branch_id' => $this->other->id]);
        $this->actingAs($admin)->delete(route('agenda.blocks.destroy', $ajeno->id))->assertNotFound();
        $this->assertModelExists($ajeno);
    }

    public function test_la_agenda_solo_entrega_estudios_y_bloqueos_de_su_unidad(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $propio = $this->studyIn($this->main);
        $this->studyIn($this->other);
        AgendaBlock::create(['branch_id' => $this->other->id, 'starts_at' => now()->setTime(8, 0), 'ends_at' => now()->setTime(9, 0)]);
        $range = ['start' => now()->startOfMonth()->toDateString(), 'end' => now()->endOfMonth()->toDateString()];

        // Pedir la otra unidad en la URL no la abre.
        $events = $this->actingAs($recepcion)->getJson(route('agenda.events', [...$range, 'branch_id' => $this->other->id]))
            ->assertOk()->json();

        $this->assertSame([$propio->id], collect($events)->pluck('id')->all());
    }

    public function test_la_pantalla_de_agenda_solo_ofrece_su_unidad_y_sus_equipos(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $propio = $this->equipmentIn($this->main);
        $this->equipmentIn($this->other);

        $this->actingAs($recepcion)->get(route('agenda.index', ['branch_id' => $this->other->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Agenda')
                ->where('selectedBranchId', $this->main->id)
                ->where('branches', fn ($branches) => collect($branches)->pluck('id')->all() === [$this->main->id])
                ->where('equipment', fn ($equipment) => collect($equipment)->pluck('id')->all() === [$propio->id]));
    }

    public function test_quien_ve_todas_agenda_y_consulta_en_cualquier_unidad(): void
    {
        $admin = $this->staff(UserRole::ADMIN, $this->main);
        $this->equipmentIn($this->main);
        $this->equipmentIn($this->other);

        $this->actingAs($admin)->get(route('agenda.index', ['branch_id' => $this->other->id]))
            ->assertInertia(fn (Assert $page) => $page->where('selectedBranchId', $this->other->id)
                ->has('branches', 2)->has('equipment', 2));

        $this->actingAs($admin)->post(route('agenda.store'), $this->appointment($this->other))->assertSessionHasNoErrors();
        $this->assertSame($this->other->id, Study::sole()->branch_id);
    }

    public function test_sin_unidad_asignada_no_agenda_en_ninguna(): void
    {
        $sinUnidad = $this->staff(UserRole::RECEPCION, null);

        $this->actingAs($sinUnidad)->post(route('agenda.store'), $this->appointment($this->main))->assertForbidden();
        $this->actingAs($sinUnidad)->get(route('agenda.index'))
            ->assertInertia(fn (Assert $page) => $page->has('branches', 0)->where('selectedBranchId', -1));
    }

    // ── Lista de trabajo ─────────────────────────────────────────────────────

    public function test_recepcion_no_registra_estudios_en_otra_unidad(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $data = ['patient_id' => $this->patient()->id, 'payer_id' => $this->payer->id, 'study_type_ids' => [$this->studyType->id]];

        $this->actingAs($recepcion)->post(route('studies.store'), [...$data, 'branch_id' => $this->other->id])->assertForbidden();
        $this->assertSame(0, Study::count());
    }

    public function test_recepcion_no_edita_ni_entrega_estudios_de_otra_unidad(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $ajeno = $this->studyIn($this->other, StudyStatus::APROBADO);

        $this->actingAs($recepcion)->put(route('studies.update', $ajeno->id), [
            'patient_id' => $ajeno->patient_id, 'payer_id' => $this->payer->id, 'study_date' => now()->toDateTimeString(),
            'study_type_ids' => [$this->studyType->id],
        ])->assertNotFound();
        $this->actingAs($recepcion)->post(route('studies.deliver', $ajeno->id), ['delivered_to' => 'Paciente'])->assertNotFound();
        $this->actingAs($recepcion)->getJson(route('studies.result-link', $ajeno->id))->assertNotFound();

        $this->assertSame(StudyStatus::APROBADO, $ajeno->fresh()->status);
    }

    public function test_la_lista_de_trabajo_solo_ofrece_su_unidad(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);

        $this->actingAs($recepcion)->get(route('worklist'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('catalogs.branches', fn ($branches) => collect($branches)->pluck('id')->all() === [$this->main->id]));
    }

    // ── Reportes ─────────────────────────────────────────────────────────────

    public function test_sin_unidad_y_sin_ver_todas_los_reportes_no_muestran_nada(): void
    {
        // Un rol con Reportes pero sin «Ver todas las unidades» (hoy Reportes es solo del Admin, BX-22;
        // se abre en la prueba para cubrir el candado por unidad).
        \Illuminate\Support\Facades\Gate::define('ver-reportes', fn () => true);
        $sinUnidad = $this->staff(UserRole::ADMINISTRATIVO, null);

        $this->actingAs($sinUnidad)->get(route('reports.index', ['branch_id' => $this->other->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('filters.branch_id', -1)->where('branchLocked', true)->has('branches', 0));
    }

    public function test_los_reportes_de_quien_no_ve_todas_quedan_en_su_unidad(): void
    {
        \Illuminate\Support\Facades\Gate::define('ver-reportes', fn () => true);
        $capturista = $this->staff(UserRole::ADMINISTRATIVO, $this->main);

        $this->actingAs($capturista)->get(route('reports.index', ['branch_id' => $this->other->id]))
            ->assertInertia(fn (Assert $page) => $page->where('filters.branch_id', $this->main->id)->where('branchLocked', true));
    }

    // ── Rutas de depuración ──────────────────────────────────────────────────

    public function test_no_existen_rutas_que_inicien_sesion_sin_contrasena(): void
    {
        $debug = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'test-'));
        $this->assertCount(0, $debug);
        $this->assertStringNotContainsString('Auth::login(', (string) file_get_contents(base_path('routes/web.php')));
    }
}
