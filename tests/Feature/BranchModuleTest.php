<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Interpretation;
use App\Models\Payment;
use App\Models\StudyCost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Módulos por unidad (paso 6 del diseño de sucursales). La otra unidad de prueba
 * hace de sucursal secundaria: agenda, lista de trabajo e interpretación, con la caja apagada (D-16). Se apaga en
 * tres capas: menú (ViewAccess), rutas (404) y datos (un estudio de esa sede no se cobra, ni Admin).
 * La unidad principal, con `modules` NULL, sigue con todo.
 */
class BranchModuleTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->other->update(['modules' => ['agenda', 'worklist', 'interpretacion']]);
    }

    public function test_el_menu_de_la_sede_solo_trae_sus_modulos(): void
    {
        $recepcionNorte = $this->staff(UserRole::RECEPCION, $this->other);
        $recepcionMatriz = $this->staff(UserRole::RECEPCION, $this->main);

        // Las llaves de vista llevan punto (menu.corte): se leen del arreglo, no con la notación de puntos.
        $views = fn (User $user) => $this->actingAs($user)->get(route('agenda.index'))->viewData('page')['props']['auth']['views'];

        $norte = $views($recepcionNorte);
        $this->assertTrue($norte['menu.agenda']);
        $this->assertTrue($norte['menu.worklist']);
        $this->assertFalse($norte['menu.corte']);
        $this->assertFalse($norte['menu.tarjetas']);
        $this->assertFalse($norte['menu.facturacion']);

        $matriz = $views($recepcionMatriz);
        $this->assertTrue($matriz['menu.corte']);
        $this->assertTrue($matriz['menu.tarjetas']);

        $this->actingAs($recepcionNorte)->get(route('agenda.index'))
            ->assertInertia(fn (Assert $page) => $page->where('branchScope.branches.0.modules', ['agenda', 'worklist', 'interpretacion']));
    }

    public function test_las_rutas_de_un_modulo_apagado_no_existen_para_la_sede(): void
    {
        $recepcionNorte = $this->staff(UserRole::RECEPCION, $this->other);
        $study = $this->studyIn($this->other, StudyStatus::EN_PROCESO);

        $this->actingAs($recepcionNorte)->get(route('corte.index'))->assertNotFound();
        $this->actingAs($recepcionNorte)->get(route('tarjetas.index'))->assertNotFound();
        $this->actingAs($recepcionNorte)->get(route('invoices.index'))->assertNotFound();
        $this->actingAs($recepcionNorte)->post(route('payments.store'), ['study_ids' => [$study->id]])->assertNotFound();

        $this->actingAs($recepcionNorte)->get(route('agenda.index'))->assertOk();
        $this->actingAs($recepcionNorte)->get(route('worklist'))->assertOk();
    }

    public function test_un_estudio_de_una_sede_sin_caja_no_se_cobra_ni_por_el_admin(): void
    {
        $admin = $this->staff(UserRole::ADMIN, $this->main);
        $study = $this->studyIn($this->other, StudyStatus::EN_PROCESO);
        StudyCost::create(['study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'price' => 1000]);

        $this->actingAs($admin)->post(route('payments.store'), [
            'study_ids' => [$study->id], 'discount_type' => 'pesos', 'discount_amount' => 0, 'payment_method' => 'efectivo',
        ])->assertSessionHasErrors('error');
        $this->assertSame(0, Payment::count());
    }

    public function test_sin_interpretacion_en_la_sede_no_se_escribe_el_reporte(): void
    {
        $this->other->update(['modules' => ['agenda', 'worklist']]);
        $medico = $this->staff(UserRole::MEDICO, $this->main);
        $study = $this->studyIn($this->other, StudyStatus::EN_PROCESO);

        $this->actingAs($medico)->post(route('interpretations.store'), [
            'study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'text' => '<p>Sin hallazgos.</p>',
        ])->assertSessionHasErrors('study_id');
        $this->assertSame(0, Interpretation::count());

        // Con la interpretación encendida (sucursal secundaria, D-16) sí.
        $this->other->update(['modules' => ['agenda', 'worklist', 'interpretacion']]);
        $this->actingAs($medico)->post(route('interpretations.store'), [
            'study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'text' => '<p>Sin hallazgos.</p>',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, Interpretation::count());
    }

    public function test_sin_agenda_en_la_sede_no_se_agenda_ahi(): void
    {
        $this->other->update(['modules' => ['worklist']]);
        $admin = $this->staff(UserRole::ADMIN, $this->main);

        $this->actingAs($admin)->post(route('agenda.store'), $this->appointment($this->other))->assertSessionHasErrors('branch_id');
    }

    public function test_el_admin_enciende_y_apaga_modulos_de_la_unidad(): void
    {
        $admin = $this->staff(UserRole::ADMIN, $this->main);
        $base = ['id' => $this->other->id, 'name' => $this->other->name];

        $this->actingAs($admin)->post(route('catalogs.branches.store'), [...$base, 'modules' => []])->assertSessionHasErrors('modules');
        $this->actingAs($admin)->post(route('catalogs.branches.store'), [...$base, 'modules' => ['agenda', 'nada']])->assertSessionHasErrors('modules.1');

        $this->actingAs($admin)->post(route('catalogs.branches.store'), [...$base, 'modules' => ['agenda', 'caja']])->assertSessionHasNoErrors();
        $this->assertSame(['agenda', 'caja'], $this->other->fresh()->modules);

        // Todos marcados = NULL (recibe también los módulos futuros).
        $all = array_map(fn ($m) => $m->value, \App\Enums\BranchModule::cases());
        $this->actingAs($admin)->post(route('catalogs.branches.store'), [...$base, 'modules' => $all])->assertSessionHasNoErrors();
        $this->assertNull($this->other->fresh()->modules);
    }
}
