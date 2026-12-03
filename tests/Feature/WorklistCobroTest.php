<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Payment;
use App\Models\Study;
use App\Models\StudyCost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Lista de trabajo y caja (hallazgos del beta). Todo ficticio.
 *  - BM-15: el desglose financiero dice quién recaudó por su nombre, no por su id.
 *  - PV-02: un estudio cancelado no se cobra ni cuenta como pendiente de cobro.
 */
class WorklistCobroTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private function pricedStudyIn(\App\Models\Branch $branch, StudyStatus $status = StudyStatus::EN_PROCESO, float $price = 1000): Study
    {
        $study = $this->studyIn($branch, $status);
        StudyCost::create(['study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'price' => $price]);

        return $study;
    }

    public function test_bm15_el_desglose_muestra_el_nombre_de_quien_recaudo(): void
    {
        $study = $this->pricedStudyIn($this->main);
        $cajera = $this->staff(UserRole::RECEPCION, $this->main);
        $cajera->forceFill(['name' => 'Cajera Ficticia'])->save();
        $payment = Payment::create(['branch_id' => $this->main->id, 'collected_by' => $cajera->id, 'payment_method' => 'efectivo',
            'subtotal' => 1000, 'tax' => 0, 'total' => 1000]);
        $payment->studies()->attach($study->id);

        $this->actingAs($cajera)->get('/main')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Worklist')
                ->where('studies.0.payments.0.collected_by.name', 'Cajera Ficticia'));

        $vue = (string) file_get_contents(resource_path('js/Pages/Worklist.vue'));
        $this->assertStringNotContainsString("honorarios (server-side)", $vue);
        $this->assertStringContainsString("pay.collected_by?.name", $vue);
    }

    public function test_pv02_un_estudio_cancelado_no_se_cobra_ni_cuenta_como_pendiente(): void
    {
        $vigente = $this->pricedStudyIn($this->main, StudyStatus::EN_PROCESO, 1000);
        $cancelado = $this->pricedStudyIn($this->main, StudyStatus::CANCELADO, 629.32);
        $cajera = $this->staff(UserRole::RECEPCION, $this->main);

        $this->actingAs($cajera)->get('/main')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.pending_count', 1)
                ->where('kpis.pending_total', fn ($v) => (float) $v === 1000.0));

        $pago = fn (Study $s) => ['study_ids' => [$s->id], 'discount_type' => 'pesos', 'discount_amount' => 0, 'payment_method' => 'efectivo'];
        $this->actingAs($cajera)->post(route('payments.store'), $pago($cancelado))->assertSessionHasErrors('error');
        $this->assertSame(0, Payment::count());
        $this->actingAs($cajera)->post(route('payments.store'), $pago($vigente))->assertSessionHasNoErrors();
        $this->assertSame(1, Payment::count());

        $vue = (string) file_get_contents(resource_path('js/Pages/Worklist.vue'));
        $this->assertStringContainsString("const canCharge = (study) => study?.status !== 6", $vue);
        $this->assertSame(2, substr_count($vue, 'v-if="canCharge('), 'Los dos botones de cobro (fila y panel) usan la misma regla.');
    }

    public function test_bx25_un_cancelado_dice_cancelado_y_no_sin_caja(): void
    {
        $vue = (string) file_get_contents(resource_path('js/Pages/Worklist.vue'));
        $cancelado = strpos($vue, '<Badge v-else-if="study.status === 6" tone="neutral">Cancelado</Badge>');
        $sinCaja = strpos($vue, ">Sin caja</Badge>");
        $this->assertNotFalse($cancelado);
        $this->assertNotFalse($sinCaja);
        $this->assertLessThan($sinCaja, $cancelado, '«Cancelado» se evalúa antes del «Sin caja» genérico.');
    }
}
