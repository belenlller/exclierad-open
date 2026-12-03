<?php

namespace Tests\Feature;

use App\Domain\Loyalty\Services\LoyaltyService;
use App\Domain\Reports\CorteService;
use App\Enums\UserRole;
use App\Models\IncomeEntry;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyPointMovement;
use App\Models\Patient;
use App\Models\PatientUser;
use App\Models\PatientUserLink;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CajaFixtures;
use Tests\TestCase;

/**
 * TARJETA DE CLIENTE FRECUENTE (fase 2).
 *
 *  - La tarjeta es de la persona (expediente); alta implícita al primer movimiento.
 *  - Solo Público en General; 1 punto = $1; acumula con IVA y por servicio (% del catálogo).
 *  - El canje es la forma de pago Puntos: no es cobro (va a "no cobrado"), el servidor valida
 *    saldo y tope ANTES de crear nada, y el canje va antes que la acumulación.
 *  - Los movimientos no se borran: se reversan. Ajuste manual con tope de 500 y motivo.
 */
class LoyaltyCardTest extends TestCase
{
    use CajaFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCaja();
    }

    /** Saldo inicial vía ajuste manual (como lo haría la administración de tarjetas). */
    private function giveBalance(Patient $patient, float $points): void
    {
        $this->actingAs($this->makeUser(UserRole::ADMIN));
        app(LoyaltyService::class)->adjust($patient, $points, 'Saldo inicial de prueba');
    }

    public function test_un_mixto_de_servicios_con_porcentajes_distintos_acumula_el_ponderado(): void
    {
        $cajero = $this->makeUser();
        $patient = $this->makePatient('Frecuente');
        $dos = $this->makeType('Servicio al 2 %', 2);
        $cinco = $this->makeType('Servicio al 5 %', 5);
        $study = $this->makeStudy([[$dos, 1000], [$cinco, 2000]], patient: $patient); // 3,480 c/IVA

        $this->pay($cajero, $study, ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();

        // 1000 × 1.16 × 2 % + 2000 × 1.16 × 5 % = 23.20 + 116.00 = 139.20 (ponderado, no 2 % parejo).
        $card = LoyaltyCard::where('patient_id', $patient->id)->firstOrFail(); // alta implícita
        $this->assertEqualsWithDelta(139.20, $card->balance(), 0.001);
        $this->assertSame(1, $card->movements()->where('type', LoyaltyPointMovement::TYPE_EARN)->count());
        $this->assertEqualsWithDelta(LoyaltyService::ACCRUAL_TAX_FACTOR, 1.16, 0.0001);
    }

    public function test_un_canje_mayor_al_saldo_rechaza_el_cobro_entero_sin_registros_huerfanos(): void
    {
        $cajero = $this->makeUser();
        $patient = $this->makePatient();
        $this->giveBalance($patient, 100);
        $study = $this->makeStudy([1000], patient: $patient);
        $keys = $this->coverKeys($study);

        $this->pay($cajero, $study, ['tenders' => [
            ['method' => 'puntos', 'amount' => 200, 'covers' => $keys],
            ['method' => 'efectivo', 'amount' => 960, 'covers' => $keys],
        ]])->assertSessionHasErrors('error');

        foreach (['payments', 'payment_tenders', 'payment_tender_covers', 'payment_categories', 'payment_study', 'income_entries'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame(1, LoyaltyPointMovement::count()); // solo el saldo inicial
        $this->assertEqualsWithDelta(100.00, app(LoyaltyService::class)->balanceFor($patient), 0.001);
    }

    public function test_el_canje_es_forma_de_pago_no_cobrada_y_va_antes_que_la_acumulacion(): void
    {
        $cajero = $this->makeUser();
        $patient = $this->makePatient();
        $this->giveBalance($patient, 100);
        $study = $this->makeStudy([1000], patient: $patient); // 1,160 c/IVA al 2 %
        $keys = $this->coverKeys($study);

        $this->pay($cajero, $study, ['tenders' => [
            ['method' => 'puntos', 'amount' => 100, 'covers' => $keys],
            ['method' => 'efectivo', 'amount' => 1060, 'covers' => $keys],
        ]])->assertSessionHasNoErrors();

        $payment = Payment::firstOrFail();
        $moves = LoyaltyPointMovement::where('payment_id', $payment->id)->orderBy('id')->get();
        $this->assertSame([LoyaltyPointMovement::TYPE_REDEEM, LoyaltyPointMovement::TYPE_EARN], $moves->pluck('type')->all());
        $this->assertEqualsWithDelta(-100.00, (float) $moves[0]->points, 0.001);
        // Acumula sobre lo REALMENTE cobrado con IVA: 1,160 − 100 de puntos = 1,060 × 2 % = 21.20.
        $this->assertEqualsWithDelta(21.20, (float) $moves[1]->points, 0.001);
        $this->assertEqualsWithDelta(21.20, app(LoyaltyService::class)->balanceFor($patient), 0.001);

        // El corte: el canje NO entra a caja; va a "Puntos canjeados (no cobrado)".
        $today = now()->toDateString();
        $r = app(CorteService::class)->build($today, $today, $cajero->id);
        $this->assertEqualsWithDelta(1060.00, $r['totals']['caja'], 0.001);
        $puntos = collect($r['blocks']['no_cobrado']['rows'])->firstWhere('method', 'puntos');
        $this->assertSame('Puntos canjeados (no cobrado)', $puntos['label']);
        $this->assertEqualsWithDelta(100.00, $puntos['total'], 0.001);
        $this->assertTrue($r['totals']['cuadra']);

        // El recibo: pagado con puntos / ganados / saldo.
        $this->actingAs($cajero)->get(route('payments.receipt', $payment->id))->assertOk()
            ->assertSee('Pagado con puntos')->assertSee('100.00 pts')->assertSee('21.20 pts');

        // El canje no es ingreso: Finanzas registra solo lo cobrado.
        $this->assertEqualsWithDelta(1060.00, (float) IncomeEntry::where('payment_id', $payment->id)->sum('amount'), 0.001);
    }

    public function test_solo_publico_en_general_acumula_y_canjea(): void
    {
        $cajero = $this->makeUser();
        $patient = $this->makePatient();
        $this->pay($cajero, $this->makeStudy([1000], $this->insurer, $patient), ['payment_method' => 'credito_convenio'])
            ->assertSessionHasNoErrors();
        $this->assertSame(0, LoyaltyCard::count());

        $this->giveBalance($patient, 50);
        $study = $this->makeStudy([100], $this->insurer, $patient);
        $this->pay($cajero, $study, ['tenders' => [
            ['method' => 'puntos', 'amount' => 50, 'covers' => $this->coverKeys($study)],
            ['method' => 'credito_convenio', 'amount' => 66, 'covers' => $this->coverKeys($study)],
        ]])->assertSessionHasErrors('error');
        $this->assertSame(1, Payment::count());
    }

    public function test_el_canje_no_pasa_del_total_ni_aplica_en_simulacro(): void
    {
        $cajero = $this->makeUser();
        $patient = $this->makePatient();
        $this->giveBalance($patient, 500);

        $study = $this->makeStudy([100], patient: $patient); // 116
        $this->pay($cajero, $study, ['tenders' => [['method' => 'puntos', 'amount' => 200]]])->assertSessionHasErrors('error');
        $this->pay($cajero, $study, ['is_drill' => true, 'tenders' => [['method' => 'puntos', 'amount' => 116]]])->assertSessionHasErrors('error');
        $this->assertSame(0, Payment::count());

        // Un simulacro tampoco acumula.
        $this->pay($cajero, $study, ['is_drill' => true, 'payment_method' => 'efectivo'])->assertSessionHasNoErrors();
        $this->assertSame(1, LoyaltyPointMovement::count());

        // Pagar todo con puntos sí se puede (hasta el total), y un cobro 100 % con puntos acumula 0.
        $this->pay($cajero, $this->makeStudy([100], patient: $patient), ['tenders' => [['method' => 'puntos', 'amount' => 116]]])
            ->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(500 - 116, app(LoyaltyService::class)->balanceFor($patient), 0.001);
        $this->assertSame(0, LoyaltyPointMovement::where('type', LoyaltyPointMovement::TYPE_EARN)->count());
        $this->assertSame(0, IncomeEntry::count()); // ni el simulacro ni el canje son ingreso
    }

    public function test_ajuste_manual_con_tope_y_motivo_y_los_movimientos_se_reversan(): void
    {
        $admin = $this->makeUser(UserRole::ADMIN);
        $recepcion = $this->makeUser();
        $patient = $this->makePatient();

        $this->actingAs($admin)->post(route('tarjetas.adjust', $patient), ['points' => 600, 'reason' => 'x'])->assertSessionHasErrors('points');
        $this->actingAs($admin)->post(route('tarjetas.adjust', $patient), ['points' => 100])->assertSessionHasErrors('reason');
        $this->actingAs($recepcion)->post(route('tarjetas.adjust', $patient), ['points' => 100, 'reason' => 'x'])->assertForbidden();
        $this->assertSame(0, LoyaltyCard::count());

        $this->actingAs($admin)->post(route('tarjetas.adjust', $patient), ['points' => 300, 'reason' => 'Migración de saldo'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('tarjetas.adjust', $patient), ['points' => -400, 'reason' => 'Error'])->assertSessionHasErrors('points');
        $this->assertEqualsWithDelta(300.00, app(LoyaltyService::class)->balanceFor($patient), 0.001);

        $movement = LoyaltyPointMovement::firstOrFail();
        $this->actingAs($admin)->post(route('tarjetas.reverse', $movement), ['reason' => 'Capturado por error'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('tarjetas.reverse', $movement), ['reason' => 'Otra vez'])->assertSessionHasErrors('reason');
        $this->assertEqualsWithDelta(0.00, app(LoyaltyService::class)->balanceFor($patient), 0.001);
        $this->assertSame(2, LoyaltyPointMovement::count());

        // Nunca se borran.
        $this->expectException(\LogicException::class);
        $movement->delete();
    }

    public function test_administracion_tarjeta_impresa_e_impresion_cr80(): void
    {
        $recepcion = $this->makeUser();
        $patient = $this->makePatient('Impresa');

        $this->actingAs($recepcion)->get('/tarjetas?q='.$patient->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Tarjetas')->has('withoutCard', 1)->where('canAdjust', false));

        // Imprimir da de alta (implícita) y muestra el código de barras del expediente.
        $this->actingAs($recepcion)->get(route('tarjetas.print', $patient))->assertOk()
            ->assertSee('Impresa')->assertSee('<svg', false)
            ->assertSee('aria-label="'.str_pad((string) $patient->id, 6, '0', STR_PAD_LEFT).'"', false);
        $this->assertSame(1, LoyaltyCard::count());

        $this->actingAs($recepcion)->post(route('tarjetas.printed', $patient))->assertSessionHasNoErrors();
        $this->assertNotNull(LoyaltyCard::firstOrFail()->printed_at);

        $this->actingAs($recepcion)->get('/tarjetas?patient='.$patient->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('selected.patient.id', $patient->id)->where('selected.balance', 0));
    }

    public function test_estado_de_cuenta_en_el_expediente_y_saldo_en_el_portal(): void
    {
        $cajero = $this->makeUser();
        $patient = $this->makePatient();
        $this->pay($cajero, $this->makeStudy([1000], patient: $patient), ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();

        $this->actingAs($this->makeUser(UserRole::ADMIN))->get("/patients/{$patient->id}/expediente")->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('loyalty.balance', 23.2)
                ->has('loyalty.movements', 1));

        $account = PatientUser::create(['name' => 'Cuenta Prueba']);
        PatientUserLink::create(['patient_user_id' => $account->id, 'patient_id' => $patient->id, 'relationship' => 'self', 'consent_at' => now()]);
        $this->actingAs($account, 'patient')->get('/portal')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('PortalHome')->where('loyalty.0.balance', 23.2));
    }

    /**
     * BM-07: una instancia que no usa puntos (FEATURE_CLIENTE_FRECUENTE=false) cobra sin acumular ni canjear,
     * sin recuadro ni confirmación en el POS, sin /tarjetas, sin pestaña en el expediente ni saldo en el portal.
     */
    public function test_bm07_con_el_programa_apagado_no_hay_puntos_en_ningun_lado(): void
    {
        config(['features.cliente_frecuente' => false]);
        $cajero = $this->makeUser();
        $patient = $this->makePatient();
        $study = $this->makeStudy([1000], patient: $patient);

        $this->actingAs($cajero)->get('/main')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('loyalty.public_payer_id', null));

        $this->pay($cajero, $study, ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();
        $this->assertSame(1, Payment::count());
        $this->assertSame(0, LoyaltyCard::count());
        $this->assertSame(0, LoyaltyPointMovement::count());

        // Canjear puntos tampoco procede: no hay paciente elegible.
        $otro = $this->makeStudy([100], patient: $patient);
        $this->pay($cajero, $otro, ['tenders' => [['method' => 'puntos', 'amount' => 10, 'covers' => $this->coverKeys($otro)],
            ['method' => 'efectivo', 'amount' => 106, 'covers' => $this->coverKeys($otro)]]])->assertSessionHasErrors('error');

        $this->actingAs($cajero)->get('/tarjetas')->assertNotFound();
        $this->assertNotContains('menu.tarjetas', \App\Support\ViewRegistry::keys());
        $this->actingAs($this->makeUser(UserRole::ADMIN))->get("/patients/{$patient->id}/expediente")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('loyalty', null));

        $account = PatientUser::create(['name' => 'Cuenta Prueba']);
        PatientUserLink::create(['patient_user_id' => $account->id, 'patient_id' => $patient->id, 'relationship' => 'self', 'consent_at' => now()]);
        $this->actingAs($account, 'patient')->get('/portal')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('PortalHome')->where('loyalty', []));
    }
}
