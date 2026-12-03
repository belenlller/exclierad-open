<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Study;
use App\Models\StudyType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Procedimientos por unidad (paso 5 del diseño de sucursales): una unidad con
 * catálogo restringido solo ofrece y acepta los servicios de su lista; una sin restringir (la
 * principal, hoy) ofrece todo, como antes. El catálogo se edita en Catálogos → Unidades.
 */
class BranchOfferTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private StudyType $tc;

    protected function setUp(): void
    {
        parent::setUp();
        $ct = \App\Models\Modality::firstOrCreate(['code' => 'CT'], ['name' => 'Tomografía']);
        $this->tc = StudyType::create(['modality_id' => $ct->id, 'name' => 'Tomografía de prueba', 'active' => true]);
        // La otra unidad solo hace la RM de prueba.
        $this->other->update(['catalog_restricted' => true]);
        $this->other->studyTypes()->sync([$this->studyType->id]);
    }

    public function test_sin_catalogo_restringido_la_unidad_ofrece_todo(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);

        $this->actingAs($recepcion)->post(route('agenda.store'), $this->appointment($this->main, ['study_type_ids' => [$this->tc->id]]))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Study::count());
    }

    public function test_con_catalogo_restringido_no_se_agenda_un_servicio_fuera_de_la_lista(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->other);

        $this->actingAs($recepcion)->post(route('agenda.store'), $this->appointment($this->other, ['study_type_ids' => [$this->tc->id]]))
            ->assertSessionHasErrors('study_type_ids');
        $this->assertSame(0, Study::count());

        $this->actingAs($recepcion)->post(route('agenda.store'), $this->appointment($this->other))->assertSessionHasNoErrors();
        $this->assertSame(1, Study::count());
    }

    public function test_la_lista_de_trabajo_tampoco_registra_un_servicio_fuera_de_la_lista(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->other);
        $data = ['patient_id' => $this->patient()->id, 'payer_id' => $this->payer->id, 'branch_id' => $this->other->id];

        $this->actingAs($recepcion)->post(route('studies.store'), [...$data, 'study_type_ids' => [$this->tc->id]])
            ->assertSessionHasErrors('study_type_ids');
        $this->assertSame(0, Study::count());
    }

    public function test_el_buscador_de_la_agenda_solo_ofrece_lo_de_la_unidad(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->other);
        $admin = $this->staff(UserRole::ADMIN, $this->main);

        $names = fn ($user, $branchId) => collect($this->actingAs($user)
            ->getJson(route('agenda.studytypes', ['q' => 'de prueba', 'branch_id' => $branchId]))->assertOk()->json())
            ->pluck('name')->sort()->values()->all();

        $this->assertSame(['RM de prueba'], $names($recepcion, $this->main->id), 'quien no ve todas busca en su unidad');
        $this->assertSame(['RM de prueba', 'Tomografía de prueba'], $names($admin, $this->main->id));
        $this->assertSame(['RM de prueba'], $names($admin, $this->other->id));
    }

    public function test_el_admin_arma_la_lista_de_servicios_de_la_unidad(): void
    {
        $admin = $this->staff(UserRole::ADMIN, $this->main);
        $base = ['id' => $this->main->id, 'name' => $this->main->name];

        $this->actingAs($admin)->post(route('catalogs.branches.store'), [...$base, 'catalog_restricted' => true, 'study_type_ids' => []])
            ->assertSessionHasErrors('study_type_ids');
        $this->actingAs($admin)->post(route('catalogs.branches.store'), [...$base, 'catalog_restricted' => true, 'study_type_ids' => [$this->tc->id]])
            ->assertSessionHasNoErrors();

        $this->assertTrue($this->main->fresh()->catalog_restricted);
        $this->assertSame([$this->tc->id], $this->main->studyTypes()->pluck('study_types.id')->all());
        $this->assertSame([$this->studyType->id], $this->main->fresh()->notOffered([$this->studyType->id, $this->tc->id]));
    }
}
