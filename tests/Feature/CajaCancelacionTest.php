<?php

namespace Tests\Feature;

use App\Domain\Billing\Services\PaymentCancellationService;
use App\Domain\Reports\CashCutService;
use App\Domain\Reports\CorteService;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\CashCut;
use App\Models\IncomeEntry;
use App\Models\LoyaltyCard;
use App\Models\Payment;
use App\Models\PaymentChangeLog;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CajaFixtures;
use Tests\TestCase;

/**
 * CANCELAR UN COBRO (P1 de caja).
 *
 *  - Motivo obligatorio y autorización de supervisión: el PIN identifica al supervisor, el rol
 *    (`supervisar-caja`) autoriza. Corte cerrado: solo el Administrador.
 *  - No se borra nada: el cobro queda cancelado con bitácora; el corte y los reportes no lo suman
 *    y el corte sigue cuadrando; el estudio vuelve a pendientes y se puede cobrar otra vez.
 */
class CajaCancelacionTest extends TestCase
{
    use CajaFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCaja();
    }

    private function corte(?int $userId = null): array
    {
        $today = now()->toDateString();

        return app(CorteService::class)->build($today, $today, $userId);
    }

    private function cancel(User $by, Payment $payment, array $payload = [])
    {
        return $this->actingAs($by)->post(route('payments.cancel', $payment), array_merge([
            'reason' => 'Se cobró al paciente equivocado',
        ], $payload));
    }

    /** Cobra un estudio y devuelve [estudio, cobro]. */
    private function charge(User $cashier, float $price, string $method, $payer = null): array
    {
        $study = $this->makeStudy([$price], $payer);
        $this->pay($cashier, $study, ['payment_method' => $method])->assertSessionHasNoErrors();

        return [$study, Payment::latest('id')->firstOrFail()];
    }

    public function test_el_corte_cuadra_antes_y_despues_de_cancelar_y_el_estudio_vuelve_a_pendientes(): void
    {
        $cajero = $this->makeUser();
        $supervisor = $this->makeUser(UserRole::ADMINISTRATIVO, pin: '4321');
        [$wrong, $cash] = $this->charge($cajero, 1000, 'efectivo');
        $this->charge($cajero, 500, 'debito');
        $this->charge($cajero, 300, 'credito_convenio', $this->insurer);

        // Antes: 1160 + 580 + 348.
        $before = $this->corte($cajero->id);
        $this->assertEqualsWithDelta(2088.00, $before['totals']['pagados'], 0.001);
        $this->assertEqualsWithDelta(1160.00, $before['totals']['caja'], 0.001);
        $this->assertTrue($before['totals']['cuadra']);
        $this->assertSame(0, $before['totals']['cancelled_count']);
        $this->assertEqualsWithDelta(1160.00 + 580.00 + 348.00, (float) IncomeEntry::sum('amount'), 0.001);

        // El cajero la pide; la autoriza el supervisor con su PIN.
        $this->cancel($cajero, $cash, ['supervisor_pin' => '4321'])->assertSessionHasNoErrors();

        $cash->refresh();
        $this->assertTrue($cash->isCancelled());
        $this->assertSame($cajero->id, (int) $cash->cancelled_by);
        $this->assertSame($supervisor->id, (int) $cash->cancel_authorized_by);
        $this->assertSame('Se cobró al paciente equivocado', $cash->cancel_reason);
        $this->assertDatabaseCount('payments', 3); // no se borra nada
        $this->assertDatabaseHas('payment_study', ['payment_id' => $cash->id, 'study_id' => $wrong->id]);

        // Después: el cancelado no suma y el corte sigue cuadrando.
        $after = $this->corte($cajero->id);
        $this->assertEqualsWithDelta(928.00, $after['totals']['pagados'], 0.001);
        $this->assertEqualsWithDelta(0.00, $after['totals']['caja'], 0.001);
        $this->assertEqualsWithDelta(580.00, $after['totals']['banco'], 0.001);
        $this->assertEqualsWithDelta(348.00, $after['totals']['no_cobrado'], 0.001);
        $this->assertTrue($after['totals']['cuadra']);
        $this->assertSame(2, $after['totals']['payments']);
        $this->assertSame(1, $after['totals']['cancelled_count']);
        $this->assertEqualsWithDelta(1160.00, $after['totals']['cancelled_total'], 0.001);
        $this->assertSame($cash->id, $after['cancelled'][0]['payment_id']);
        $this->assertSame($supervisor->name, $after['cancelled'][0]['cancel_authorized_by']);
        $this->assertNotContains($cash->id, array_column($after['detail'], 'payment_id'));

        // El estudio vuelve a pendientes (venta del día sin cambio) y a la caja.
        $this->assertSame([$wrong->id], array_column($after['pending'], 'study_id'));
        $this->assertEqualsWithDelta($before['totals']['venta'], $after['totals']['venta'], 0.001);
        $this->assertFalse(Study::find($wrong->id)->isPaid());

        // Finanzas: el ingreso se compensa con uno negativo; el original se queda.
        $this->assertSame(4, IncomeEntry::count());
        $this->assertEqualsWithDelta(-1160.00, (float) IncomeEntry::where('payment_id', $cash->id)->where('amount', '<', 0)->sum('amount'), 0.001);
        $this->assertEqualsWithDelta(580.00 + 348.00, (float) IncomeEntry::sum('amount'), 0.001);

        // Bitácora: payment_change_logs y audit_log.
        $log = PaymentChangeLog::where('payment_id', $cash->id)->where('field', 'estado')->firstOrFail();
        $this->assertSame(['vigente', 'Se cobró al paciente equivocado', false], [$log->old_value, $log->reason, $log->after_close]);
        $this->assertStringStartsWith('cancelado', $log->new_value);
        $this->assertSame(1, AuditLog::where('action', 'PAYMENT_CANCEL')->where('model_id', $cash->id)->count());

        // Se vuelve a cobrar bien.
        $this->pay($cajero, $wrong, ['payment_method' => 'debito'])->assertSessionHasNoErrors();
        $again = $this->corte($cajero->id);
        $this->assertEqualsWithDelta(2088.00, $again['totals']['pagados'], 0.001);
        $this->assertEqualsWithDelta(1740.00, $again['totals']['banco'], 0.001);
        $this->assertTrue($again['totals']['cuadra']);
        $this->assertSame([], $again['pending']);

        // La pantalla del corte lista el cancelado aparte.
        $this->actingAs($cajero)->get('/corte')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Corte')
            ->where('report.totals.cuadra', true)
            ->where('report.totals.cancelled_count', 1)
            ->where('report.cancelled.0.payment_id', $cash->id)
            ->where('puedeCancelarCobros', true));
    }

    public function test_motivo_obligatorio_y_pin_de_un_supervisor_activo(): void
    {
        $cajero = $this->makeUser();
        $otraRecepcion = $this->makeUser(UserRole::RECEPCION, pin: '1111');
        $inactivo = $this->makeUser(UserRole::ADMIN, pin: '2222');
        $inactivo->forceFill(['active' => false])->save();
        [, $payment] = $this->charge($cajero, 1000, 'efectivo');

        $this->cancel($cajero, $payment, ['reason' => '', 'supervisor_pin' => '9999'])->assertSessionHasErrors('reason');
        $this->cancel($cajero, $payment, ['reason' => 'mal'])->assertSessionHasErrors('reason');
        $this->cancel($cajero, $payment)->assertSessionHasErrors('supervisor_pin');
        // El PIN de alguien que no es supervisor, o de un supervisor inactivo, no autoriza.
        $this->cancel($cajero, $payment, ['supervisor_pin' => '1111'])->assertSessionHasErrors('supervisor_pin');
        $this->cancel($cajero, $payment, ['supervisor_pin' => '2222'])->assertSessionHasErrors('supervisor_pin');

        $this->assertFalse($payment->fresh()->isCancelled());
        $this->assertSame(2, AuditLog::where('action', 'PAYMENT_CANCEL_PIN_REJECTED')->count());
        $this->assertSame(0, PaymentChangeLog::count());
        $this->assertNotNull($otraRecepcion->id);
    }

    public function test_los_pin_fallidos_frenan_al_quinto_intento(): void
    {
        $cajero = $this->makeUser();
        $this->makeUser(UserRole::ADMIN, pin: '7777');
        [, $payment] = $this->charge($cajero, 1000, 'efectivo');
        RateLimiter::clear(PaymentCancellationService::pinKey($cajero));

        for ($i = 0; $i < PaymentCancellationService::PIN_MAX_ATTEMPTS; $i++) {
            $this->cancel($cajero, $payment, ['supervisor_pin' => '0000'])->assertSessionHasErrors('supervisor_pin');
        }
        // Ya frenado: ni el PIN correcto pasa hasta que venza la espera.
        $this->cancel($cajero, $payment, ['supervisor_pin' => '7777'])
            ->assertSessionHasErrors(['supervisor_pin' => 'Demasiados PIN incorrectos. Espera 15 min o pide al supervisor que cancele.']);
        $this->assertFalse($payment->fresh()->isCancelled());
    }

    public function test_un_supervisor_cancela_sin_pin_y_otros_cajeros_o_el_capturista_no_pueden(): void
    {
        $cajero = $this->makeUser();
        $otro = $this->makeUser();
        $capturista = $this->makeUser(UserRole::CAPTURISTA);
        $medico = $this->makeUser(UserRole::MEDICO);
        $supervisor = $this->makeUser(UserRole::ADMINISTRATIVO);
        [, $payment] = $this->charge($cajero, 1000, 'efectivo');

        $this->cancel($otro, $payment, ['supervisor_pin' => 'x'])->assertForbidden();
        $this->cancel($capturista, $payment)->assertForbidden();
        $this->cancel($medico, $payment)->assertForbidden();
        $this->assertFalse($payment->fresh()->isCancelled());

        $this->cancel($supervisor, $payment)->assertSessionHasNoErrors();
        $payment->refresh();
        $this->assertSame($supervisor->id, (int) $payment->cancelled_by);
        $this->assertSame($supervisor->id, (int) $payment->cancel_authorized_by);

        // Ya cancelado: no se cancela dos veces ni se corrige.
        $this->cancel($supervisor, $payment)->assertSessionHasErrors('error');
        $this->actingAs($supervisor)->patch(route('payments.update', $payment), ['notes' => 'otra'])->assertSessionHasErrors('error');
        $this->assertSame(1, PaymentChangeLog::where('payment_id', $payment->id)->count());
    }

    public function test_con_el_corte_cerrado_solo_el_admin_cancela_y_queda_marcado_en_revisar(): void
    {
        $cajero = $this->makeUser();
        $supervisor = $this->makeUser(UserRole::ADMINISTRATIVO, pin: '5555');
        $admin = $this->makeUser(UserRole::ADMIN);
        [, $payment] = $this->charge($cajero, 1000, 'efectivo');
        $this->charge($cajero, 500, 'efectivo');
        $cut = app(CashCutService::class)->close($cajero->id, now()->toDateString(), $cajero);
        $this->assertEqualsWithDelta(1740.00, (float) $cut->totals['pagados'], 0.001);

        // Ni con PIN de supervisor ni el supervisor mismo: el corte está cerrado.
        $this->cancel($cajero, $payment, ['supervisor_pin' => '5555'])->assertForbidden();
        $this->cancel($supervisor, $payment)->assertForbidden();
        $this->assertFalse($payment->fresh()->isCancelled());

        $this->cancel($admin, $payment)->assertSessionHasNoErrors();
        $this->assertTrue($payment->fresh()->isCancelled());

        // El cierre no se edita: el corte cuadra con lo vigente y Revisar avisa que cambió.
        $r = $this->corte($cajero->id);
        $this->assertTrue($r['totals']['cuadra']);
        $this->assertEqualsWithDelta(580.00, $r['totals']['pagados'], 0.001);
        $this->assertEqualsWithDelta(1740.00, (float) CashCut::find($cut->id)->totals['pagados'], 0.001);
        $this->assertContains('corte_cambio', array_column($r['review'], 'kind'));
        $log = PaymentChangeLog::where('payment_id', $payment->id)->where('field', 'estado')->firstOrFail();
        $this->assertTrue($log->after_close);
        $this->assertSame($cut->id, (int) $log->cash_cut_id);
        $this->assertSame(1, AuditLog::where('action', 'PAYMENT_CANCEL_AFTER_CLOSE')->count());
    }

    public function test_un_cobro_con_factura_viva_no_se_cancela(): void
    {
        $supervisor = $this->makeUser(UserRole::ADMIN);
        [, $payment] = $this->charge($supervisor, 1000, 'transferencia');
        $emisorId = DB::table('emisores')->insertGetId(['name' => 'Emisor Ficticio', 'created_at' => now(), 'updated_at' => now()]);
        $clientId = DB::table('clients')->insertGetId([
            'legal_name' => 'Cliente Ficticio', 'tax_id' => 'XAXX010101000', 'tax_system' => '616', 'zip' => '00000',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $invoiceId = DB::table('invoices')->insertGetId([
            'type' => 'normal', 'emisor_id' => $emisorId, 'client_id' => $clientId, 'branch_id' => $this->branch->id,
            'status' => 'stamped', 'total' => 1160, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('invoice_payment')->insert(['invoice_id' => $invoiceId, 'payment_id' => $payment->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->cancel($supervisor, $payment)
            ->assertSessionHasErrors(['error' => 'Este cobro tiene una factura (CFDI) timbrada: cancela primero la factura en Facturación.']);
        $this->assertFalse($payment->fresh()->isCancelled());

        // Con la factura cancelada (flujo CFDI), el cobro sí se cancela.
        DB::table('invoices')->where('id', $invoiceId)->update(['status' => 'canceled']);
        $this->cancel($supervisor, $payment)->assertSessionHasNoErrors();
        $this->assertTrue($payment->fresh()->isCancelled());
    }

    public function test_los_puntos_del_cobro_se_reversan(): void
    {
        $cajero = $this->makeUser(UserRole::ADMIN);
        $patient = $this->makePatient('Frecuente');
        $study = $this->makeStudy([[$this->makeType('Al 5 %', 5), 1000]], patient: $patient);
        $this->pay($cajero, $study, ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();
        $card = LoyaltyCard::where('patient_id', $patient->id)->firstOrFail();
        $this->assertEqualsWithDelta(58.00, $card->balance(), 0.001);

        $this->cancel($cajero, Payment::latest('id')->first())->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(0.00, $card->fresh()->balance(), 0.001);
        $this->assertSame(1, $card->movements()->where('type', 'reverso')->count());
    }

    public function test_los_reportes_y_la_factura_global_no_cuentan_el_cancelado(): void
    {
        $admin = $this->makeUser(UserRole::ADMIN);
        [$study, $payment] = $this->charge($admin, 1000, 'efectivo');
        $this->charge($admin, 500, 'efectivo');
        $this->cancel($admin, $payment)->assertSessionHasNoErrors();
        $month = ['start_date' => now()->startOfMonth()->toDateString(), 'end_date' => now()->endOfMonth()->toDateString()];

        $this->actingAs($admin)->get('/reports?'.http_build_query(['tipo' => 'directivo'] + $month))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('report.payerSummary.0.total_collected', 580));

        $this->actingAs($admin)->get('/reports?'.http_build_query(['tipo' => 'sabana'] + $month))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('report.totals.paid', 580)
            ->where('report.totals.pending', 1160));
        $lines = collect($this->actingAs($admin)->get('/reports?'.http_build_query(['tipo' => 'sabana'] + $month))
            ->viewData('page')['props']['report']['lines'])->keyBy('study_id');
        $this->assertSame('Pendiente', $lines[$study->id]['status']);

        $this->actingAs($admin)->get('/reports?'.http_build_query(['tipo' => 'modalidad'] + $month))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('report.rows.0.amount', 580));

        $this->assertNotContains($payment->id, array_column(
            $this->actingAs($admin)->getJson(route('invoices.global.pending'))->json('payments') ?? [], 'id',
        ));
    }
}
