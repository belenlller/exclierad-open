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
 * BX-18: en una sede activa sin el módulo de caja (p. ej. una sucursal secundaria) el tablero y la Lista de trabajo no muestran
 * dinero: ni «Recaudación hoy», «Por cobrar», «Lista · por cobrar», la columna «Total s/IVA», el estado
 * «Sin pago» ni el desglose financiero. Con caja, o con «todas las unidades», sigue igual. Todo ficticio.
 */
class SedeSinCajaSinDineroTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private const MONEY_WIDGETS = ['recaudacion_hoy', 'por_cobrar', 'lista_por_cobrar', 'descuentos_periodo', 'ingresos_dia', 'recaudacion_unidad'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->other->update(['modules' => ['agenda', 'worklist', 'interpretacion', 'portal']]);
    }

    private function pricedStudyIn(\App\Models\Branch $branch): void
    {
        $study = $this->studyIn($branch, StudyStatus::EN_PROCESO);
        StudyCost::create(['study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'price' => 2715.52]);
    }

    public function test_recepcion_de_una_sede_sin_caja_no_recibe_dinero_en_la_lista(): void
    {
        $this->pricedStudyIn($this->other);

        $this->actingAs($this->staff(UserRole::RECEPCION, $this->other))->get('/main')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Worklist')
                ->where('showMoney', false)
                ->where('kpis.today_collection', null)
                ->where('kpis.pending_total', null)
                ->has('studies.0.costs.0', fn (Assert $cost) => $cost->missing('price')->etc()));
    }

    public function test_recepcion_de_una_sede_sin_caja_no_ve_widgets_de_dinero_en_el_tablero(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->other);
        $recepcion->forceFill(['dashboard_widgets' => ['estudios_hoy', 'recaudacion_hoy', 'por_cobrar', 'lista_por_cobrar']])->save();

        $this->actingAs($recepcion)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('enabled', ['estudios_hoy'])
                ->where('catalog', fn ($catalog) => ! collect($catalog)->pluck('key')->intersect(self::MONEY_WIDGETS)->count()));
    }

    public function test_con_caja_o_con_todas_las_unidades_el_dinero_sigue(): void
    {
        $this->pricedStudyIn($this->main);
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $this->actingAs($recepcion)->get('/main')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('showMoney', true)
                ->where('kpis.pending_total', fn ($v) => (float) $v === 2715.52));

        // El Administrador ve todas: con «todas» hay dinero; al elegir la sede sin caja, no.
        $admin = $this->staff(UserRole::ADMIN, null);
        $this->actingAs($admin)->get('/main?branch_id=')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('showMoney', true));
        $this->actingAs($admin)->get('/main?branch_id='.$this->other->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('showMoney', false));
        $this->actingAs($admin)->get(route('dashboard', ['branch_id' => $this->other->id]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('catalog', fn ($catalog) => ! collect($catalog)->pluck('key')->intersect(self::MONEY_WIDGETS)->count()));
        $this->actingAs($admin)->get(route('dashboard', ['branch_id' => $this->main->id]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('catalog', fn ($catalog) => collect($catalog)->pluck('key')->contains('recaudacion_hoy')));
    }
}
