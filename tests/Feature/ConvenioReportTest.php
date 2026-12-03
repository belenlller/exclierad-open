<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\Study;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CajaFixtures;
use Tests\TestCase;

/**
 * REPORTE POR CONVENIO (P1 de caja; el «reporte de dependencia»):
 * la cuenta por cobrar a cada convenio en un mes (lo que NO se cobró en caja, sin cancelados), por
 * servicio, con precio de convenio, orden médica, cobro y factura; totales con IVA; y una segunda
 * vista con lo cobrado. CSV (Excel) y PDF carta. Todo ficticio.
 */
class ConvenioReportTest extends TestCase
{
    use CajaFixtures;
    use RefreshDatabase;

    private const MONTH = '2026-09';

    private const DAY = '2026-09-15 10:00:00';

    private Payer $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCaja();
        $this->empresa = Payer::create(['name' => 'Empresa Demo', 'active' => true]);
    }

    /**
     * Mes de la aseguradora:
     *  A  1000 + 500 sin cobro, con orden médica  → por cobrar 1,740
     *  B  2000 crédito convenio, con factura        → por cobrar 2,320 (facturado)
     *  C  1000 coaseguro: efectivo 116 + crédito    → por cobrar 1,044; cobrado al paciente 116
     *  D   800 pagado en efectivo                   → cobrado al paciente 928 (no se le cobra al convenio)
     *  E   600 cobrado con factura concentradora    → cobrado al convenio 696
     *  I   400 con su cobro CANCELADO               → por cobrar 464
     *  Fuera: un estudio cancelado, uno de otro mes, uno de Público en General y uno de la empresa.
     *
     * @return array<string, Study>
     */
    private function scenario(): array
    {
        $cajero = $this->makeUser(UserRole::ADMIN);
        $s = [];
        $s['A'] = $this->makeStudy([1000, 500], $this->insurer, date: self::DAY);

        $s['B'] = $this->makeStudy([2000], $this->insurer, date: self::DAY);
        $this->pay($cajero, $s['B'], ['payment_method' => 'credito_convenio'])->assertSessionHasNoErrors();
        $this->stampInvoice(Payment::latest('id')->first(), 'normal', '123');

        $s['C'] = $this->makeStudy([1000], $this->insurer, date: self::DAY);
        $keys = $this->coverKeys($s['C']);
        $this->pay($cajero, $s['C'], ['tenders' => [
            ['method' => 'efectivo', 'amount' => 116, 'covers' => $keys],
            ['method' => 'credito_convenio', 'amount' => 1044, 'covers' => $keys],
        ]])->assertSessionHasNoErrors();

        $s['D'] = $this->makeStudy([800], $this->insurer, date: self::DAY);
        $this->pay($cajero, $s['D'], ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();

        $s['E'] = $this->makeStudy([600], $this->insurer, date: self::DAY);
        $this->pay($cajero, $s['E'], ['payment_method' => 'transferencia'])->assertSessionHasNoErrors();
        $this->stampInvoice(Payment::latest('id')->first(), 'concentradora', '124');

        $s['I'] = $this->makeStudy([400], $this->insurer, date: self::DAY);
        $this->pay($cajero, $s['I'], ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();
        $this->actingAs($cajero)->post(route('payments.cancel', Payment::latest('id')->first()), ['reason' => 'Cobro equivocado'])
            ->assertSessionHasNoErrors();

        $this->makeStudy([9000], $this->insurer, status: StudyStatus::CANCELADO, date: self::DAY);
        $this->makeStudy([9000], $this->insurer, date: '2026-08-31 23:00:00');
        $this->makeStudy([9000], $this->publicPayer, date: self::DAY);
        $s['H'] = $this->makeStudy([300], $this->empresa, date: self::DAY);

        return $s;
    }

    private function stampInvoice(Payment $payment, string $type, string $folio): void
    {
        $emisorId = DB::table('emisores')->insertGetId(['name' => 'Emisor Ficticio', 'created_at' => now(), 'updated_at' => now()]);
        $clientId = DB::table('clients')->insertGetId([
            'legal_name' => 'Aseguradora Demo SA', 'tax_id' => 'AAA010101AAA', 'tax_system' => '601', 'zip' => '00000',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $invoiceId = DB::table('invoices')->insertGetId([
            'type' => $type, 'emisor_id' => $emisorId, 'client_id' => $clientId, 'branch_id' => $this->branch->id,
            'status' => 'stamped', 'series' => 'F', 'folio' => $folio, 'total' => $payment->total, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('invoice_payment')->insert(['invoice_id' => $invoiceId, 'payment_id' => $payment->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function report(array $query = []): array
    {
        $admin = $this->makeUser(UserRole::ADMIN);

        return $this->actingAs($admin)->get('/reports?'.http_build_query(['tipo' => 'convenio', 'mes' => self::MONTH] + $query))
            ->assertOk()
            ->viewData('page')['props']['report'];
    }

    public function test_por_cobrar_al_convenio_es_lo_que_no_se_cobro_en_caja_y_cuadra_por_servicio(): void
    {
        $s = $this->scenario();

        $r = $this->report(['payer_id' => $this->insurer->id]);

        $this->assertSame('por_cobrar', $r['view']);
        $this->assertSame(['from' => '2026-09-01', 'to' => '2026-09-30'], $r['period']);
        $this->assertSame('Aseguradora Demo', $r['payer']['name']);
        $lines = collect($r['lines'])->groupBy('study_id');
        // Lo pagado en caja (D), lo cobrado con concentradora (E) y lo cancelado no se le cobra al convenio.
        $this->assertEqualsCanonicalizing([$s['A']->id, $s['B']->id, $s['C']->id, $s['I']->id], $lines->keys()->all());
        $this->assertSame(4, $r['totals']['studies']);
        $this->assertSame(5, $r['totals']['lines']);
        $this->assertEqualsWithDelta(1740 + 2320 + 1044 + 464, $r['totals']['due'], 0.001);
        $this->assertEqualsWithDelta(4800.00, $r['totals']['due_subtotal'], 0.001);
        $this->assertEqualsWithDelta(768.00, $r['totals']['due_iva'], 0.001);
        $this->assertEqualsWithDelta(1740 + 464, $r['totals']['pending'], 0.001);    // sin cobro
        $this->assertEqualsWithDelta(2320 + 1044, $r['totals']['credit'], 0.001);    // crédito convenio en caja
        $this->assertEqualsWithDelta(2320, $r['totals']['invoiced'], 0.001);
        $this->assertEqualsWithDelta(4900 * 1.16, $r['totals']['total'], 0.001);     // precio de convenio

        // A: dos servicios con su precio de convenio; la orden médica todavía no se captura (columna vacía).
        $this->assertSame([1160.0, 580.0], $lines[$s['A']->id]->pluck('due')->map(fn ($v) => (float) $v)->all());
        $this->assertSame([null, null], [$lines[$s['A']->id][0]['order_folio'], $lines[$s['A']->id][0]['order_date']]);
        $this->assertSame([1000.0, 160.0, 1160.0], [(float) $lines[$s['A']->id][0]['subtotal'], (float) $lines[$s['A']->id][0]['iva'], (float) $lines[$s['A']->id][0]['total']]);
        $this->assertSame(['pendiente', 'Sin cobro'], [$lines[$s['A']->id][0]['cobro'], $lines[$s['A']->id][0]['cobro_label']]);
        // B: crédito convenio, ya facturado.
        $this->assertSame(['credito', 'F 123'], [$lines[$s['B']->id][0]['cobro'], $lines[$s['B']->id][0]['invoice']]);
        // C: coaseguro: solo la parte del convenio; lo que el paciente pagó en caja no cuenta.
        $this->assertEqualsWithDelta(1044, $lines[$s['C']->id][0]['due'], 0.001);
        // I: su cobro se canceló, vuelve a sin cobro.
        $this->assertSame('pendiente', $lines[$s['I']->id][0]['cobro']);
    }

    public function test_la_vista_cobrado_trae_lo_que_si_se_cobro(): void
    {
        $s = $this->scenario();

        $r = $this->report(['payer_id' => $this->insurer->id, 'vista' => 'cobrado']);

        $this->assertSame('cobrado', $r['view']);
        $lines = collect($r['lines'])->keyBy('study_id');
        $this->assertEqualsCanonicalizing([$s['C']->id, $s['D']->id, $s['E']->id], $lines->keys()->all());
        $this->assertEqualsWithDelta(116 + 928, $r['totals']['patient_paid'], 0.001);
        $this->assertEqualsWithDelta(696, $r['totals']['convenio_paid'], 0.001);
        $this->assertEqualsWithDelta(116 + 928 + 696, $r['totals']['collected'], 0.001);
        $this->assertEqualsWithDelta(696, $r['totals']['invoiced'], 0.001);
        $this->assertSame(['concentradora', 'F 124'], [$lines[$s['E']->id]['cobro'], $lines[$s['E']->id]['invoice']]);
        $this->assertSame('pagado', $lines[$s['D']->id]['cobro']);
    }

    public function test_sin_convenio_elegido_salen_todos_menos_publico_en_general(): void
    {
        $s = $this->scenario();

        $r = $this->report();

        $this->assertSame(['Aseguradora Demo', 'Empresa Demo'], array_column($r['byPayer'], 'payer'));
        $this->assertSame(5, $r['totals']['studies']);
        $this->assertEqualsWithDelta(348.00, collect($r['byPayer'])->firstWhere('payer', 'Empresa Demo')['pending'], 0.001);
        $this->assertContains($s['H']->id, array_column($r['lines'], 'study_id'));
        $this->assertNotContains('Público en General', array_column($r['lines'], 'payer'));
    }

    public function test_exporta_csv_y_pdf_con_constancia_y_solo_para_quien_ve_reportes(): void
    {
        $this->scenario();
        $admin = $this->makeUser(UserRole::ADMIN);
        $query = http_build_query(['tipo' => 'convenio', 'mes' => self::MONTH, 'payer_id' => $this->insurer->id]);

        $csv = $this->actingAs($admin)->get('/reports/export?'.$query);
        $csv->assertOk();
        $body = $csv->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $this->assertStringContainsString('"Reporte por convenio · Por cobrar al convenio","Aseguradora Demo","2026-09-01 a 2026-09-30"', $body);
        $this->assertStringContainsString('TOTAL,4,5,4800.00,768.00,5568.00,2204.00,3364.00,2320.00', $body);

        $cobrado = $this->actingAs($admin)->get('/reports/export?'.$query.'&vista=cobrado')->streamedContent();
        $this->assertStringContainsString('TOTAL,3,3,1044.00,696.00,1740.00,696.00', $cobrado);

        $pdf = $this->actingAs($admin)->get('/reports/convenio/pdf?'.$query);
        $pdf->assertOk();
        $this->assertStringContainsString('application/pdf', $pdf->headers->get('Content-Type'));

        $this->assertSame([['CSV', 'por_cobrar'], ['CSV', 'cobrado'], ['PDF', 'por_cobrar']], AuditLog::where('action', 'REPORT_EXPORT')
            ->orderBy('id')->get()->map(fn ($a) => [$a->new_values['formato'], $a->new_values['vista']])->all());

        $recepcion = $this->makeUser(UserRole::RECEPCION);
        $this->actingAs($recepcion)->get('/reports/convenio/pdf?'.$query)->assertForbidden();
        $this->actingAs($recepcion)->get('/reports/export?'.$query)->assertForbidden();
    }

    public function test_la_pantalla_trae_convenios_y_filtros(): void
    {
        $this->scenario();
        $admin = $this->makeUser(UserRole::ADMIN);

        $this->actingAs($admin)->get('/reports?'.http_build_query(['tipo' => 'convenio', 'mes' => self::MONTH, 'payer_id' => $this->insurer->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports')
                ->where('tipo', 'convenio')
                ->where('filters.payer_id', $this->insurer->id)
                ->where('filters.vista', 'por_cobrar')
                ->where('filters.start_date', '2026-09-01')
                ->where('filters.end_date', '2026-09-30')
                ->has('payers', 3));
    }
}
