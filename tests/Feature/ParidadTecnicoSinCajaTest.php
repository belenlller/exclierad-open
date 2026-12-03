<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Payment;
use App\Models\StudyCost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Paridad por nivel, punto 3 (PA-05, decisión de producto, 2026-10-24): el técnico NO cobra ni ve totales de caja,
 * y la lista le oculta el total y el pago.
 * Recepción sigue cobrando. Todo ficticio.
 */
class ParidadTecnicoSinCajaTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private function pricedStudy(): \App\Models\Study
    {
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        StudyCost::create([
            'study_id' => $study->id, 'study_type_id' => $this->studyType->id,
            'price' => 1500, 'doctor_fee' => 300, 'technician_fee' => 100, 'material_cost' => 50,
        ]);

        return $study;
    }

    public function test_el_tecnico_no_tiene_los_permisos_de_caja_y_recepcion_si(): void
    {
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);

        foreach (['cobrar', 'ver-corte', 'facturar'] as $gate) {
            $this->assertFalse(Gate::forUser($tecnico)->allows($gate), "el técnico no debe poder «{$gate}»");
            $this->assertTrue(Gate::forUser($recepcion)->allows($gate), "recepción sí «{$gate}»");
        }
    }

    public function test_el_tecnico_no_entra_a_cobro_corte_tarjetas_facturas_ni_recibos(): void
    {
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);
        $study = $this->pricedStudy();

        $this->actingAs($tecnico)->post(route('payments.store'), ['study_ids' => [$study->id]])->assertForbidden();
        $this->actingAs($tecnico)->get(route('corte.index'))->assertForbidden();
        $this->actingAs($tecnico)->get(route('tarjetas.index'))->assertForbidden();
        $this->actingAs($tecnico)->get(route('invoices.index'))->assertForbidden();
        $this->actingAs($tecnico)->get(route('payments.receipt', 1))->assertForbidden();
        $this->assertSame(0, Payment::count());
    }

    public function test_la_lista_de_trabajo_no_le_manda_dinero_al_tecnico(): void
    {
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);
        $study = $this->pricedStudy();

        $this->actingAs($tecnico)->get('/main')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Worklist')
                ->where('showMoney', false)
                ->where('kpis.today_collection', null)
                ->where('kpis.pending_total', null)
                ->where('studies.0.id', $study->id)
                ->has('studies.0.payments', 0)
                ->has('studies.0.costs.0', fn (Assert $cost) => $cost->missing('price')->missing('doctor_fee')
                    ->missing('technician_fee')->missing('material_cost')->etc())
                ->where('auth.views', fn ($views) => ! $views['menu.corte'] && ! $views['menu.tarjetas'] && ! $views['menu.facturacion'])
                // La matriz de precios llega en los catálogos diferidos (C-1), vacía para el técnico.
                ->loadDeferredProps(fn (Assert $reload) => $reload->where('heavyCatalogs.pricingMatrix', [])));
    }

    public function test_recepcion_sigue_viendo_precios_y_totales(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $this->pricedStudy();

        $this->actingAs($recepcion)->get('/main')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('showMoney', true)
                ->where('kpis.pending_total', fn ($v) => (float) $v === 1500.0)
                ->where('studies.0.costs.0.price', fn ($v) => (float) $v === 1500.0));
    }

    public function test_el_tablero_no_le_muestra_recaudacion_al_tecnico(): void
    {
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);
        $tecnico->forceFill(['dashboard_widgets' => ['recaudacion_hoy', 'por_cobrar', 'ingresos_dia', 'estudios_hoy']])->save();

        $this->actingAs($tecnico)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('enabled', ['estudios_hoy'])
                ->where('catalog', fn ($catalog) => ! collect($catalog)->pluck('key')->intersect(['recaudacion_hoy', 'por_cobrar', 'lista_por_cobrar'])->count()));
    }

    public function test_el_tecnico_no_ve_precios_en_el_buscador_de_servicios(): void
    {
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);
        \App\Models\PriceList::create(['study_type_id' => $this->studyType->id, 'payer_id' => $this->payer->id, 'price' => 900]);

        $this->actingAs($tecnico)->getJson(route('agenda.studytypes', ['q' => 'RM', 'payer_id' => $this->payer->id]))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.price', null);
        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main))
            ->getJson(route('agenda.studytypes', ['q' => 'RM', 'payer_id' => $this->payer->id]))
            ->assertOk()->assertJsonPath('0.price', 900);
    }
}
