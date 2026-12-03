<?php

namespace Tests\Feature;

use App\Domain\Billing\Services\PaymentFiscalService;
use App\Domain\Reports\CorteService;
use App\Enums\PaymentMethod;
use App\Enums\PaymentMethodKind;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CashCut;
use App\Models\ClinicalFile;
use App\Models\DiscountReason;
use App\Models\IncomeEntry;
use App\Models\Payment;
use App\Models\PaymentChangeLog;
use App\Models\PaymentTender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CajaFixtures;
use Tests\TestCase;

/**
 * CAJA, CORTE Y CIERRE (fase 1): reglas de negocio probadas en operación real.
 *
 *  - El corte cuadra: pagados = cobrado (caja + banco) + no cobrado.
 *  - Cortesía, convenio y canje no inflan la caja.
 *  - Mixto sin "qué ampara" se rechaza; tarjeta sin dígitos se cobra.
 *  - Descuento > 10 % solo con PIN de Administrador (el rol se verifica en el servidor).
 *  - Corte cerrado: el cajero ya no edita ni cobra; el Admin corrige con bitácora.
 *  - Cierre automático idempotente. Tres cubos de facturación. Simulacros fuera del corte.
 */
class CajaCorteTest extends TestCase
{
    use CajaFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCaja();
    }

    private function corte(?int $userId = null, ?int $branchId = null): array
    {
        $today = now()->toDateString();

        return app(CorteService::class)->build($today, $today, $userId, $branchId);
    }

    public function test_el_corte_cuadra_con_mixto_transferencia_convenio_y_cortesia(): void
    {
        $cajero = $this->makeUser();

        // Mixto: efectivo 800 + débito 460 sobre 1,160 → cambio 100 (sale del efectivo).
        $a = $this->makeStudy([1000]);
        $this->pay($cajero, $a, ['tenders' => [
            ['method' => 'efectivo', 'amount' => 800, 'covers' => $this->coverKeys($a)],
            ['method' => 'debito', 'amount' => 460, 'covers' => $this->coverKeys($a)],
        ]])->assertSessionHasNoErrors();
        $this->pay($cajero, $this->makeStudy([500]), ['payment_method' => 'transferencia', 'invoice_intent' => 'CD'])->assertSessionHasNoErrors();
        $this->pay($cajero, $this->makeStudy([1000], $this->insurer), ['payment_method' => 'credito_convenio'])->assertSessionHasNoErrors();
        $this->pay($cajero, $this->makeStudy([200]), ['payment_method' => 'cortesia'])->assertSessionHasNoErrors();

        $r = $this->corte($cajero->id);

        $this->assertEqualsWithDelta(3132.00, $r['totals']['pagados'], 0.001);   // 1160 + 580 + 1160 + 232
        $this->assertEqualsWithDelta(700.00, $r['totals']['caja'], 0.001);       // 800 − 100 de cambio
        $this->assertEqualsWithDelta(1040.00, $r['totals']['banco'], 0.001);     // 460 + 580
        $this->assertEqualsWithDelta(1740.00, $r['totals']['cobrado'], 0.001);
        $this->assertEqualsWithDelta(1392.00, $r['totals']['no_cobrado'], 0.001); // 1160 + 232
        $this->assertTrue($r['totals']['cuadra']);
        $this->assertSame([], array_values(array_filter($r['review'], fn ($i) => $i['kind'] === 'no_cuadra')));

        $this->actingAs($cajero)->get('/corte')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Corte')
            ->where('report.totals.cuadra', true)
            ->where('report.totals.payments', 4));
    }

    public function test_una_cortesia_o_un_convenio_no_inflan_la_caja(): void
    {
        $cajero = $this->makeUser();
        $this->pay($cajero, $this->makeStudy([1000]), ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();
        $this->pay($cajero, $this->makeStudy([200]), ['payment_method' => 'cortesia'])->assertSessionHasNoErrors();
        $this->pay($cajero, $this->makeStudy([300], $this->insurer), ['payment_method' => 'credito_convenio'])->assertSessionHasNoErrors();

        $r = $this->corte($cajero->id);

        $this->assertEqualsWithDelta(1160.00, $r['blocks']['caja']['total'], 0.001);
        $this->assertEqualsWithDelta(0.00, $r['blocks']['banco']['total'], 0.001);
        $this->assertEqualsWithDelta(580.00, $r['blocks']['no_cobrado']['total'], 0.001); // 232 + 348
        $noCobrado = collect($r['blocks']['no_cobrado']['rows'])->keyBy('method');
        $this->assertEqualsWithDelta(232.00, $noCobrado['cortesia']['total'], 0.001);
        $this->assertEqualsWithDelta(348.00, $noCobrado['credito_convenio']['total'], 0.001);
        $this->assertTrue($r['totals']['cuadra']);

        // Finanzas: la cortesía no es ingreso; el convenio sí (por cobrar).
        $this->assertEqualsWithDelta(1160.00 + 348.00, (float) IncomeEntry::sum('amount'), 0.001);
        $this->assertSame(2, IncomeEntry::count());
    }

    public function test_un_mixto_sin_que_ampara_se_rechaza_y_con_ampara_se_guarda(): void
    {
        $cajero = $this->makeUser();
        $study = $this->makeStudy([600, 400]); // 2 servicios → 1,160 c/IVA
        [$k1, $k2] = $this->coverKeys($study);

        // Sin "qué ampara".
        $this->pay($cajero, $study, ['tenders' => [
            ['method' => 'efectivo', 'amount' => 600],
            ['method' => 'debito', 'amount' => 560],
        ]])->assertSessionHasErrors('error');
        $this->assertDatabaseCount('payments', 0);

        // Ampara, pero un servicio queda sin amparar.
        $this->pay($cajero, $study, ['tenders' => [
            ['method' => 'efectivo', 'amount' => 600, 'covers' => [$k1]],
            ['method' => 'debito', 'amount' => 560, 'covers' => [$k1]],
        ]])->assertSessionHasErrors('error');
        $this->assertDatabaseCount('payments', 0);

        // Ampara un servicio ajeno al cobro.
        $this->pay($cajero, $study, ['tenders' => [
            ['method' => 'efectivo', 'amount' => 600, 'covers' => [$k1, '999999:1']],
            ['method' => 'debito', 'amount' => 560, 'covers' => [$k2]],
        ]])->assertSessionHasErrors('error');
        $this->assertDatabaseCount('payments', 0);

        // Correcto: cada forma dice qué ampara y entre ambas amparan todo.
        $this->pay($cajero, $study, ['tenders' => [
            ['method' => 'efectivo', 'amount' => 696, 'covers' => [$k1]],
            ['method' => 'debito', 'amount' => 464, 'covers' => [$k2]],
        ]])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_tender_covers', 2);

        $detail = $this->corte($cajero->id)['detail'][0];
        $this->assertNotContains('mixto_sin_ampara', $detail['flags']);
        $this->assertCount(1, $detail['tenders'][0]['covers_labels']);
    }

    public function test_solo_el_efectivo_da_cambio(): void
    {
        $cajero = $this->makeUser();
        $study = $this->makeStudy([1000]);

        $this->pay($cajero, $study, ['tenders' => [
            ['method' => 'debito', 'amount' => 1200, 'covers' => $this->coverKeys($study)],
        ]])->assertSessionHasErrors('error');
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_tarjeta_sin_digitos_se_cobra_y_con_digitos_los_conserva(): void
    {
        $cajero = $this->makeUser();

        $this->pay($cajero, $this->makeStudy([1000]), ['payment_method' => 'credito'])->assertSessionHasNoErrors();
        $this->pay($cajero, $this->makeStudy([1000]), ['tenders' => [
            ['method' => 'debito', 'amount' => 1160, 'card_last4' => '', 'card_bank' => ''],
        ]])->assertSessionHasNoErrors();
        $conDatos = $this->makeStudy([1000]);
        $this->pay($cajero, $conDatos, ['tenders' => [
            ['method' => 'debito', 'amount' => 1160, 'card_last4' => '4321', 'card_bank' => 'BANCO DEMO'],
        ]])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('payments', 3);
        $tender = PaymentTender::where('card_last4', '4321')->firstOrFail();
        $this->assertSame('BANCO DEMO', $tender->card_bank);

        $this->actingAs($cajero)->get(route('payments.receipt', $tender->payment_id))
            ->assertOk()->assertSee('4321')->assertSee('BANCO DEMO');
    }

    public function test_descuento_de_15_por_ciento_requiere_pin_de_admin(): void
    {
        $cajero = $this->makeUser(UserRole::RECEPCION, '5151');
        $administrativo = $this->makeUser(UserRole::ADMINISTRATIVO, '2121');
        $admin = $this->makeUser(UserRole::ADMIN, '9191');
        $motivo = DiscountReason::create(['name' => 'Promoción'])->id;
        $study = $this->makeStudy([1000]);
        $quince = ['discount_type' => 'percentage', 'discount_amount' => 15, 'discount_reason_id' => $motivo, 'payment_method' => 'efectivo'];

        // Sin PIN.
        $this->pay($cajero, $study, $quince)->assertSessionHasErrors('error');
        // PIN de alguien que NO es Admin (el PIN identifica; el rol autoriza).
        $this->pay($cajero, $study, $quince + ['discount_approver_pin' => '2121'])->assertSessionHasErrors('error');
        // PIN propio de cajero.
        $this->pay($cajero, $study, $quince + ['discount_approver_pin' => '5151'])->assertSessionHasErrors('error');
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(2, AuditLog::where('action', 'DISCOUNT_PIN_REJECTED')->count());

        // Con PIN de Admin: pasa, y queda quién aprobó.
        $this->pay($cajero, $study, $quince + ['discount_approver_pin' => '9191'])->assertSessionHasNoErrors();
        $payment = Payment::firstOrFail();
        $this->assertSame($admin->id, (int) $payment->discount_approved_by);
        $this->assertEqualsWithDelta(150.00, (float) $payment->discount_amount, 0.001);
        $this->assertSame(1, AuditLog::where('action', 'DISCOUNT_APPROVED')->where('model_id', $payment->id)->count());

        // 10 % exacto no necesita aprobación.
        $this->pay($cajero, $this->makeStudy([1000]), ['discount_type' => 'percentage', 'discount_amount' => 10,
            'discount_reason_id' => $motivo, 'payment_method' => 'efectivo'])->assertSessionHasNoErrors();
        $this->assertNull(Payment::latest('id')->first()->discount_approved_by);

        // Un Admin que cobra se aprueba a sí mismo.
        $this->pay($admin, $this->makeStudy([1000]), $quince)->assertSessionHasNoErrors();
        $this->assertSame($admin->id, (int) Payment::latest('id')->first()->discount_approved_by);
        $this->assertNotNull($administrativo);
    }

    public function test_los_pin_incorrectos_se_frenan(): void
    {
        $cajero = $this->makeUser();
        $this->makeUser(UserRole::ADMIN, '9191');
        $motivo = DiscountReason::create(['name' => 'Promoción'])->id;
        $study = $this->makeStudy([1000]);
        $quince = ['discount_type' => 'percentage', 'discount_amount' => 15, 'discount_reason_id' => $motivo, 'payment_method' => 'efectivo'];

        foreach (['0001', '0002', '0003', '0004', '0005'] as $pin) {
            $this->pay($cajero, $study, $quince + ['discount_approver_pin' => $pin])->assertSessionHasErrors('error');
        }
        // Aun con el PIN correcto, el freno manda.
        $this->pay($cajero, $study, $quince + ['discount_approver_pin' => '9191'])->assertSessionHasErrors('error');
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_un_corte_cerrado_bloquea_la_edicion_del_cajero_y_el_admin_corrige_con_bitacora(): void
    {
        $cajero = $this->makeUser();
        $admin = $this->makeUser(UserRole::ADMIN, '9191');
        $this->pay($cajero, $this->makeStudy([1000]), ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();
        $payment = Payment::firstOrFail();

        // Corte abierto: el cajero corrige su cobro y queda en la bitácora.
        $this->actingAs($cajero)->patch(route('payments.update', $payment), ['billing_folio' => 'A-10'])->assertSessionHasNoErrors();
        $this->assertSame('A-10', $payment->fresh()->billing_folio);
        $this->assertSame(1, PaymentChangeLog::where('payment_id', $payment->id)->count());

        // El cajero cierra su corte.
        $this->actingAs($cajero)->post(route('corte.close'), ['fecha' => now()->toDateString(), 'usuario' => $cajero->id])
            ->assertSessionHasNoErrors();
        $cut = CashCut::firstOrFail();
        $this->assertSame(CashCut::TYPE_MANUAL, $cut->close_type);
        $this->assertEqualsWithDelta(1160.00, (float) $cut->totals['pagados'], 0.001);

        // Ya no edita…
        $this->actingAs($cajero)->patch(route('payments.update', $payment), ['billing_folio' => 'A-11'])->assertForbidden();
        $this->assertSame('A-10', $payment->fresh()->billing_folio);
        // …ni cobra ese día.
        $this->pay($cajero, $this->makeStudy([500]), ['payment_method' => 'efectivo'])->assertSessionHasErrors('error');
        $this->assertDatabaseCount('payments', 1);

        // El Admin sí, pero con motivo.
        $this->actingAs($admin)->patch(route('payments.update', $payment), ['billing_folio' => 'A-11'])->assertSessionHasErrors('reason');
        $tender = $payment->tenders()->first();
        $this->actingAs($admin)->patch(route('payments.update', $payment), [
            'billing_folio' => 'A-11',
            'tenders' => [['id' => $tender->id, 'method' => 'transferencia']],
            'reason' => 'Se capturó efectivo y fue transferencia',
        ])->assertSessionHasNoErrors();

        $this->assertSame('A-11', $payment->fresh()->billing_folio);
        $logs = PaymentChangeLog::where('payment_id', $payment->id)->where('after_close', true)->get();
        $this->assertCount(2, $logs); // folio + forma
        $this->assertSame($cut->id, (int) $logs->first()->cash_cut_id);
        $this->assertSame(1, AuditLog::where('action', 'PAYMENT_EDIT_AFTER_CLOSE')->count());

        // El corte cerrado muestra que cambió después del cierre (caja → banco).
        $r = $this->corte($cajero->id);
        $this->assertContains('corte_cambio', array_column($r['review'], 'kind'));
        $this->assertEqualsWithDelta(1160.00, $r['totals']['banco'], 0.001);

        // La bitácora es append-only.
        $this->expectException(\LogicException::class);
        $logs->first()->update(['new_value' => 'otro']);
    }

    public function test_el_cierre_automatico_es_idempotente(): void
    {
        $uno = $this->makeUser();
        $dos = $this->makeUser();
        $this->pay($uno, $this->makeStudy([1000]), ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();
        $this->pay($dos, $this->makeStudy([500]), ['payment_method' => 'debito'])->assertSessionHasNoErrors();

        $this->artisan('caja:cerrar-cortes')->expectsOutputToContain('Cortes cerrados: 2')->assertSuccessful();
        $snapshot = CashCut::orderBy('id')->get()->map->only(['user_id', 'totals', 'closed_at'])->all();

        $this->artisan('caja:cerrar-cortes')->expectsOutputToContain('Cortes cerrados: 0 · ya estaban cerrados: 2')->assertSuccessful();
        $this->assertSame(2, CashCut::count());
        $this->assertEquals($snapshot, CashCut::orderBy('id')->get()->map->only(['user_id', 'totals', 'closed_at'])->all());
        $this->assertTrue(CashCut::all()->every(fn ($c) => $c->close_type === CashCut::TYPE_AUTO && $c->closed_by === null));

        // El disparador de Cloud Scheduler exige el token y también es idempotente.
        config(['services.scheduler.token' => 'token-de-prueba']);
        $this->post('/tasks/close-cash-cuts')->assertForbidden();
        $this->post('/tasks/close-cash-cuts', [], ['X-Scheduler-Token' => 'token-de-prueba'])->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(2, CashCut::count());
    }

    public function test_los_tres_cubos_de_facturacion_se_clasifican(): void
    {
        $cajero = $this->makeUser();
        $mk = fn (array $payload) => tap($this->pay($cajero, $this->makeStudy([100]), $payload))->assertSessionHasNoErrors();

        $mk(['payment_method' => 'efectivo', 'billing_folio' => 'F-123']);                              // facturado
        $mk(['payment_method' => 'efectivo', 'billing_folio' => 'PENDIENTE', 'invoice_intent' => 'PG']); // por facturar
        $mk(['payment_method' => 'efectivo', 'invoice_intent' => 'CD']);                                // por facturar (vacío con intención)
        $mk(['payment_method' => 'efectivo', 'billing_folio' => 'ver con la contadora el lunes']);      // revisar
        $mk(['payment_method' => 'efectivo', 'billing_folio' => 'SIN FAC']);                            // no se factura
        $mk(['payment_method' => 'efectivo']);                                                          // no se factura
        $mixto = $this->makeStudy([100]);
        $this->pay($cajero, $mixto, ['tenders' => [                                                     // mixto sin marca = PG
            ['method' => 'efectivo', 'amount' => 60, 'covers' => $this->coverKeys($mixto)],
            ['method' => 'debito', 'amount' => 56, 'covers' => $this->coverKeys($mixto)],
        ]])->assertSessionHasNoErrors();

        $r = $this->corte($cajero->id);
        $buckets = array_column($r['detail'], 'bucket');

        $this->assertSame([
            PaymentFiscalService::BUCKET_FACTURADO,
            PaymentFiscalService::BUCKET_POR_FACTURAR,
            PaymentFiscalService::BUCKET_POR_FACTURAR,
            PaymentFiscalService::BUCKET_REVISAR,
            PaymentFiscalService::BUCKET_NO_SE_FACTURA,
            PaymentFiscalService::BUCKET_NO_SE_FACTURA,
            PaymentFiscalService::BUCKET_POR_FACTURAR,
        ], $buckets);
        // El efectivo del mixto PG va completo a "por facturar".
        $this->assertEqualsWithDelta(116.00 * 3, $r['billing']['por_facturar']['total'], 0.001);
        $this->assertSame('PG', end($r['detail'])['effective_intent']);
        // Los cubos suman lo pagado.
        $this->assertEqualsWithDelta($r['totals']['pagados'], array_sum(array_column($r['billing'], 'total')), 0.001);
        // El folio dudoso aparece en Revisar.
        $this->assertContains('folio_dudoso', array_column($r['review'], 'kind'));
    }

    public function test_la_forma_sat_de_un_mixto_es_la_de_mayor_monto_sin_contar_puntos(): void
    {
        $fiscal = app(PaymentFiscalService::class);
        $payment = new Payment(['total' => 1160, 'payment_method' => 'puntos']);
        $payment->setRelation('tenders', collect([
            new PaymentTender(['method' => 'puntos', 'amount' => 900]),
            new PaymentTender(['method' => 'debito', 'amount' => 160]),
            new PaymentTender(['method' => 'efectivo', 'amount' => 100]),
        ]));

        $this->assertSame('28', $fiscal->satFormaPago($payment)); // débito, no puntos
        $this->assertSame('PG', $fiscal->effectiveIntent($payment)); // mixto sin marca
    }

    public function test_un_simulacro_no_cuenta_y_se_ve_aparte(): void
    {
        $cajero = $this->makeUser();
        $this->pay($cajero, $this->makeStudy([1000]), ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();
        $this->pay($cajero, $this->makeStudy([500]), ['payment_method' => 'efectivo', 'is_drill' => true])->assertSessionHasNoErrors();

        $r = $this->corte($cajero->id);

        $this->assertSame(1, $r['totals']['payments']);
        $this->assertEqualsWithDelta(1160.00, $r['totals']['caja'], 0.001);
        $this->assertCount(1, $r['drills']);
        $this->assertEqualsWithDelta(580.00, $r['totals']['drills_total'], 0.001);
        $this->assertSame(1, IncomeEntry::count()); // el simulacro no es ingreso
    }

    public function test_solo_el_admin_marca_un_simulacro_despues_de_cobrar(): void
    {
        $cajero = $this->makeUser();
        $this->pay($cajero, $this->makeStudy([1000]), ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();
        $payment = Payment::firstOrFail();

        $this->actingAs($cajero)->patch(route('payments.update', $payment), ['is_drill' => true])->assertForbidden();
        $this->assertFalse($payment->fresh()->is_drill);
    }

    public function test_los_pendientes_excluyen_cancelados_y_agendados(): void
    {
        $cajero = $this->makeUser();
        $pendiente = $this->makeStudy([1000]);
        $this->makeStudy([700], status: StudyStatus::CANCELADO);
        $this->makeStudy([800], status: StudyStatus::AGENDADO);

        $r = app(CorteService::class)->build(now()->toDateString(), now()->toDateString(), $cajero->id, null, $this->branch->id);

        $this->assertSame([$pendiente->id], array_column($r['pending'], 'study_id'));
        $this->assertEqualsWithDelta(1160.00, $r['totals']['pendientes'], 0.001);
    }

    public function test_el_corte_maestro_es_por_unidad(): void
    {
        $otra = Branch::create(['name' => 'Otra Unidad']);
        $admin = $this->makeUser(UserRole::ADMIN);
        $cajeroA = $this->makeUser();
        $cajeroB = $this->makeUser(UserRole::RECEPCION, null, $otra);
        $this->pay($cajeroA, $this->makeStudy([1000]), ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();
        $this->pay($cajeroB, $this->makeStudy([500], branch: $otra), ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();

        $this->actingAs($admin)->get('/corte?usuario=maestro&branch_id='.$otra->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('esMaestro', true)
                ->where('report.totals.payments', 1)
                ->where('report.totals.pagados', 580));
        // La unidad elegida queda activa en la sesión (selector global): «todas» se pide con branch_id vacío.
        $this->actingAs($admin)->get('/corte?usuario=maestro&branch_id=')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('report.totals.payments', 2));
    }

    public function test_el_supervisor_cierra_el_corte_de_otro_y_el_cajero_no(): void
    {
        $cajero = $this->makeUser();
        $otro = $this->makeUser();
        $supervisor = $this->makeUser(UserRole::ADMINISTRATIVO);
        $this->pay($otro, $this->makeStudy([1000]), ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();
        $fecha = now()->toDateString();

        $this->actingAs($cajero)->post(route('corte.close'), ['fecha' => $fecha, 'usuario' => $otro->id])->assertForbidden();
        $this->assertSame(0, CashCut::count());

        $this->actingAs($supervisor)->post(route('corte.close'), ['fecha' => $fecha, 'usuario' => $otro->id])->assertSessionHasNoErrors();
        $this->assertSame($supervisor->id, (int) CashCut::firstOrFail()->closed_by);
    }

    public function test_un_supervisor_reabre_el_corte_con_motivo_y_el_automatico_lo_vuelve_a_cerrar(): void
    {
        $cajero = $this->makeUser();
        $supervisor = $this->makeUser(UserRole::ADMINISTRATIVO);
        $fecha = now()->toDateString();
        $this->pay($cajero, $this->makeStudy([1000]), ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();
        $this->actingAs($cajero)->post(route('corte.close'), ['fecha' => $fecha, 'usuario' => $cajero->id])->assertSessionHasNoErrors();

        // El cajero no reabre; el supervisor sí, pero con motivo.
        $this->actingAs($cajero)->post(route('corte.reopen'), ['fecha' => $fecha, 'usuario' => $cajero->id, 'reason' => 'Faltó un cobro'])->assertForbidden();
        $this->actingAs($supervisor)->post(route('corte.reopen'), ['fecha' => $fecha, 'usuario' => $cajero->id])->assertSessionHasErrors('reason');
        $this->assertSame(1, CashCut::current()->count());

        $this->actingAs($supervisor)->post(route('corte.reopen'), [
            'fecha' => $fecha, 'usuario' => $cajero->id, 'reason' => 'Faltó registrar un cobro en efectivo',
        ])->assertSessionHasNoErrors();

        $this->assertSame(0, CashCut::current()->count());
        $reopened = CashCut::firstOrFail();
        $this->assertNull($reopened->is_current);
        $this->assertSame($supervisor->id, (int) $reopened->reopened_by);
        $this->assertSame(1, PaymentChangeLog::whereNull('payment_id')->where('cash_cut_id', $reopened->id)->where('new_value', 'reabierto')->count());
        $this->assertSame(1, AuditLog::where('action', 'CASH_CUT_REOPEN')->count());

        // El cajero vuelve a cobrar…
        $this->pay($cajero, $this->makeStudy([500]), ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();
        $this->assertSame(2, Payment::count());

        // …y el cierre automático lo vuelve a cerrar, con un cierre nuevo (el anterior queda de historial).
        $this->artisan('caja:cerrar-cortes')->assertSuccessful();
        $this->assertSame(2, CashCut::count());
        $current = CashCut::current()->firstOrFail();
        $this->assertSame(CashCut::TYPE_AUTO, $current->close_type);
        $this->assertEqualsWithDelta(1740.00, (float) $current->totals['pagados'], 0.001);

        $this->actingAs($supervisor)->get('/corte?usuario='.$cajero->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('reaperturas', 1)->where('puedeReabrir', true)
                ->where('report.changes', fn ($changes) => collect($changes)->contains('field', 'corte')));
    }

    public function test_recepcion_solo_ve_su_propio_corte(): void
    {
        $cajero = $this->makeUser();
        $otro = $this->makeUser();
        $administrativo = $this->makeUser(UserRole::ADMINISTRATIVO);
        $this->pay($otro, $this->makeStudy([1000]), ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();

        $this->actingAs($cajero)->get('/corte?usuario='.$otro->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('puedeVerTodos', false)
                ->where('usuarioActual', $cajero->id)->where('report.totals.payments', 0));
        $this->actingAs($cajero)->get('/corte?usuario=maestro')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('esMaestro', false)->where('report.totals.payments', 0));

        $this->actingAs($administrativo)->get('/corte?usuario='.$otro->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('puedeVerTodos', true)->where('report.totals.payments', 1));
    }

    public function test_exporta_el_corte_a_csv(): void
    {
        $cajero = $this->makeUser();
        $this->pay($cajero, $this->makeStudy([1000]), ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();

        $response = $this->actingAs($cajero)->get('/corte/export');
        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $csv = $response->streamedContent();
        $this->assertStringContainsString('Caja', $csv);
        $this->assertStringContainsString('1160.00', $csv);
    }

    public function test_el_reporte_de_corte_usa_el_mismo_motor(): void
    {
        $admin = $this->makeUser(UserRole::ADMIN);
        $cajero = $this->makeUser();
        $this->pay($cajero, $this->makeStudy([1000]), ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();
        $this->pay($cajero, $this->makeStudy([200]), ['payment_method' => 'cortesia'])->assertSessionHasNoErrors();
        $hoy = now()->toDateString();

        $this->actingAs($admin)->get("/reports?tipo=corte&start_date={$hoy}&end_date={$hoy}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('report.totals.total', 1392)
                ->where('report.totals.cobrado', 1160)
                ->where('report.totals.no_cobrado', 232)
                ->where('report.totals.cuadra', true));
    }

    public function test_no_cobrado_coincide_con_la_clase_del_enum(): void
    {
        $fromEnum = PaymentMethod::valuesOfKind(PaymentMethodKind::NO_COBRADO);
        $list = CorteService::NOT_COLLECTED_METHODS;
        sort($fromEnum);
        sort($list);

        $this->assertSame($fromEnum, $list);
        $this->assertCount(8, PaymentMethod::cases());
    }

    public function test_las_formas_de_pago_se_renombran_u_ocultan_pero_no_se_borran(): void
    {
        $admin = $this->makeUser(UserRole::ADMIN);

        $this->actingAs($admin)->put('/catalogs/payment-methods/debito', ['label' => 'Débito', 'active' => true])->assertSessionHasNoErrors();
        $this->actingAs($admin)->put('/catalogs/payment-methods/transferencia', ['label' => 'Transferencia', 'active' => false])->assertSessionHasNoErrors();
        $this->actingAs($admin)->put('/catalogs/payment-methods/efectivo', ['label' => 'Efectivo', 'active' => false])->assertSessionHasErrors('label');
        $this->actingAs($admin)->put('/catalogs/payment-methods/inexistente', ['label' => 'X', 'active' => true])->assertNotFound();
        $this->actingAs($admin)->delete('/catalogs/payment-methods/debito')->assertStatus(405);

        $this->actingAs($admin)->get('/catalogs')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('paymentMethods', 8)
            ->where('paymentMethods', fn ($methods) => collect($methods)->firstWhere('method', 'debito')['label'] === 'Débito'
                && collect($methods)->firstWhere('method', 'transferencia')['active'] === false));

        // Oculta = fuera del POS.
        $this->pay($admin, $this->makeStudy([100]), ['payment_method' => 'transferencia'])->assertSessionHasErrors('error');
        // Puntos nunca se elige a mano.
        $this->pay($admin, $this->makeStudy([100]), ['payment_method' => 'puntos'])->assertSessionHasErrors('error');
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_la_orden_de_solicitud_se_adjunta_descarga_y_borra_con_bitacora(): void
    {
        Storage::fake(config('filesystems.uploads_disk'));
        $admin = $this->makeUser(UserRole::ADMIN);
        $study = $this->makeStudy([1000]);

        $this->actingAs($admin)->post(route('studies.request-files.store', $study), [
            'file' => UploadedFile::fake()->create('orden.pdf', 120, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $file = ClinicalFile::where('kind', ClinicalFile::KIND_SOLICITUD)->firstOrFail();
        $this->assertSame($study->patient_id, $file->patient_id);
        $this->assertSame(1, $study->requestFiles()->count());

        $this->actingAs($admin)->get(route('studies.request-files.download', $file))->assertOk();
        $this->actingAs($admin)->delete(route('studies.request-files.destroy', $file))->assertSessionHasNoErrors();

        Storage::disk(config('filesystems.uploads_disk'))->assertMissing($file->file_path);
        $this->assertSame(3, AuditLog::whereIn('action', [
            'STUDY_REQUEST_FILE_UPLOAD', 'STUDY_REQUEST_FILE_VIEW', 'STUDY_REQUEST_FILE_DELETE',
        ])->count());
    }
}
